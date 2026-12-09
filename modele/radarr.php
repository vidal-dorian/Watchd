<?php
// modele/radarr.php - Dialogue et suivi d'état avec l'API Radarr (v3)
ob_start();

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        if (ob_get_length()) {
            ob_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'message' => 'Erreur PHP : ' . $err['message'] . ' (ligne ' . $err['line'] . ')'
        ]);
    }
});

require_once __DIR__ . '/connexionBd.php';

// Nettoie tout éventuel Warning PHP émis lors de l'inclusion pour préserver le JSON
if (ob_get_length()) {
    ob_clean();
}
header('Content-Type: application/json; charset=utf-8');

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$tmdbId = (int)($input['tmdb_id'] ?? 0);
$action = $input['action'] ?? 'status';

if (!$tmdbId) {
    echo json_encode(['success' => false, 'message' => 'ID TMDB manquant']);
    exit;
}

function verifierConfigRadarr() {
    foreach (['RADARR_URL', 'RADARR_API_KEY', 'RADARR_ROOT_FOLDER', 'RADARR_QUALITY_PROFILE_ID'] as $const) {
        if (!defined($const) || constant($const) === '') {
            throw new Exception("Constante $const manquante ou vide dans secrets.php");
        }
    }
}

function radarrApi($endpoint, $method = 'GET', $payload = null) {
    $ch = curl_init(rtrim(RADARR_URL, '/') . '/api/v3' . $endpoint);
    $headers = [
        'X-Api-Key: ' . RADARR_API_KEY,
        'Content-Type: application/json',
        'Accept: application/json'
    ];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 10,
    ]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    }
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        throw new Exception('Radarr injoignable : ' . $err);
    }
    return ['code' => $code, 'data' => json_decode($body, true)];
}

function trouverFilmRadarr($tmdbId) {
    $res = radarrApi('/movie');
    if ($res['code'] !== 200 || !is_array($res['data'])) {
        throw new Exception('Erreur Radarr lors de la lecture du catalogue (HTTP ' . $res['code'] . ')');
    }
    foreach ($res['data'] as $film) {
        if ((int)($film['tmdbId'] ?? 0) === $tmdbId) {
            return $film;
        }
    }
    return null;
}

function analyserEtatRadarr($existant) {
    if (!$existant) {
        return [
            'state'  => 'not_added',
            'label'  => 'Radarr',
            'pill'   => '',
            'detail' => 'Télécharger ce film via Radarr',
            'icon'   => 'fa-download',
            'active' => false,
        ];
    }

    $movieId = (int)$existant['id'];

    if (!empty($existant['hasFile'])) {
        $qualite = $existant['movieFile']['quality']['quality']['name'] ?? '';
        $taille  = !empty($existant['movieFile']['size'])
            ? round($existant['movieFile']['size'] / 1073741824, 1) . ' Go'
            : '';
        $infos = implode(' · ', array_filter([$qualite, $taille]));

        return [
            'state'  => 'ready',
            'label'  => 'Téléchargé',
            'pill'   => 'Téléchargé' . ($qualite ? " ($qualite)" : ''),
            'detail' => 'Disponible sur le NAS' . ($infos ? " — $infos" : ''),
            'icon'   => 'fa-circle-check',
            'active' => false,
        ];
    }

    $queueRes = radarrApi('/queue/details?movieId=' . $movieId);
    $items = $queueRes['data']['records'] ?? $queueRes['data'] ?? [];
    $q = null;
    if (is_array($items)) {
        foreach ($items as $item) {
            if ((int)($item['movieId'] ?? 0) === $movieId) {
                $q = $item;
                break;
            }
        }
    }

    if ($q && is_array($q)) {
        $status        = strtolower($q['status'] ?? '');
        $trackedStatus = strtolower($q['trackedDownloadStatus'] ?? '');
        $trackedState  = $q['trackedDownloadState'] ?? '';
        $releaseTitle  = $q['title'] ?? 'Source trouvée';
        $size          = (float)($q['size'] ?? 0);
        $sizeLeft      = (float)($q['sizeleft'] ?? 0);
        $pct           = $size > 0 ? max(0, min(100, (int)round((($size - $sizeLeft) / $size) * 100))) : 0;
        $timeLeft      = !empty($q['timeleft']) ? ' (reste ' . $q['timeleft'] . ')' : '';

        $avertissement = $q['errorMessage'] ?? '';
        if (!$avertissement && !empty($q['statusMessages'][0]['messages'][0])) {
            $avertissement = $q['statusMessages'][0]['messages'][0];
        }

        if (in_array($trackedState, ['importPending', 'importing'], true)) {
            return [
                'state'  => 'downloading',
                'label'  => 'Importation…',
                'pill'   => 'Importation en cours',
                'detail' => "Déplacement vers le NAS : $releaseTitle",
                'icon'   => 'fa-file-import',
                'active' => true,
            ];
        }

        if ($status === 'failed' || $trackedStatus === 'error') {
            return [
                'state'  => 'warning',
                'label'  => 'Échec DL',
                'pill'   => 'Échec téléchargement',
                'detail' => $avertissement ?: "Erreur sur $releaseTitle",
                'icon'   => 'fa-triangle-exclamation',
                'active' => false,
            ];
        }

        if ($status === 'warning' || $trackedStatus === 'warning') {
            return [
                'state'  => 'warning',
                'label'  => "Attente source ($pct%)",
                'pill'   => "Attente source · $pct%",
                'detail' => ($avertissement ?: 'Aucune source active (stagnant)') . " — $releaseTitle",
                'icon'   => 'fa-hourglass-half',
                'active' => true,
            ];
        }

        if ($status === 'paused') {
            return [
                'state'  => 'warning',
                'label'  => "En pause ($pct%)",
                'pill'   => "En pause · $pct%",
                'detail' => "Téléchargement en pause : $releaseTitle",
                'icon'   => 'fa-pause',
                'active' => false,
            ];
        }

        if ($status === 'queued' || $status === 'delay') {
            return [
                'state'  => 'warning',
                'label'  => 'En attente',
                'pill'   => 'En file d’attente',
                'detail' => "Source trouvée, en attente du client : $releaseTitle",
                'icon'   => 'fa-clock',
                'active' => true,
            ];
        }

        if ($pct === 0 && $sizeLeft >= $size) {
            return [
                'state'  => 'warning',
                'label'  => 'Attente source (0%)',
                'pill'   => 'Attente de pairs (0%)',
                'detail' => "Source trouvée, connexion aux pairs : $releaseTitle",
                'icon'   => 'fa-hourglass-half',
                'active' => true,
            ];
        }

        return [
            'state'  => 'downloading',
            'label'  => "DL $pct%",
            'pill'   => "Téléchargement · $pct%",
            'detail' => "$releaseTitle$timeLeft",
            'icon'   => 'fa-arrow-down',
            'active' => true,
        ];
    }

    $cmdRes = radarrApi('/command');
    foreach ($cmdRes['data'] ?? [] as $cmd) {
        $cmdStatus = strtolower($cmd['status'] ?? '');
        $cmdName   = $cmd['name'] ?? '';
        $ids       = $cmd['body']['movieIds'] ?? [];
        if (in_array($cmdStatus, ['queued', 'started'], true) && $cmdName === 'MoviesSearch' && in_array($movieId, $ids)) {
            return [
                'state'  => 'searching',
                'label'  => 'Recherche…',
                'pill'   => 'Recherche de source…',
                'detail' => 'Radarr interroge tes indexeurs…',
                'icon'   => 'fa-magnifying-glass',
                'active' => true,
            ];
        }
    }

    if (empty($existant['isAvailable'])) {
        return [
            'state'  => 'empty',
            'label'  => 'Pas sorti',
            'pill'   => 'Surveillé (pas encore sorti)',
            'detail' => 'Radarr surveille ce film et le lancera dès sa sortie',
            'icon'   => 'fa-clock',
            'active' => false,
        ];
    }

    return [
        'state'  => 'empty',
        'label'  => 'Aucune source',
        'pill'   => 'Aucune source trouvée',
        'detail' => 'Surveillé par Radarr, mais aucune release trouvée (cliquer pour relancer)',
        'icon'   => 'fa-circle-xmark',
        'active' => false,
    ];
}

try {
    verifierConfigRadarr();
    $existant = trouverFilmRadarr($tmdbId);

    if ($action === 'status') {
        echo json_encode(array_merge(['success' => true], analyserEtatRadarr($existant)));
        exit;
    }

    if ($existant) {
        radarrApi('/command', 'POST', [
            'name'     => 'MoviesSearch',
            'movieIds' => [$existant['id']]
        ]);
        echo json_encode([
            'success' => true,
            'message' => 'Recherche relancée sur Radarr',
            'state'   => 'searching',
            'label'   => 'Recherche…',
            'pill'    => 'Recherche de source…',
            'detail'  => 'Radarr interroge tes indexeurs…',
            'icon'    => 'fa-magnifying-glass',
            'active'  => true,
        ]);
        exit;
    }

    $lookup = radarrApi('/movie/lookup/tmdb?tmdbId=' . $tmdbId);
    if ($lookup['code'] !== 200 || empty($lookup['data'])) {
        throw new Exception('Film introuvable sur le lookup Radarr');
    }

    $movieData = $lookup['data'];
    $movieData['qualityProfileId'] = RADARR_QUALITY_PROFILE_ID;
    $movieData['rootFolderPath']   = RADARR_ROOT_FOLDER;
    $movieData['monitored']        = true;
    $movieData['addOptions']       = ['searchForMovie' => true];

    $add = radarrApi('/movie', 'POST', $movieData);
    if ($add['code'] >= 200 && $add['code'] < 300 && !empty($add['data']['id'])) {
        echo json_encode([
            'success' => true,
            'message' => 'Ajouté à Radarr (recherche lancée)',
            'state'   => 'searching',
            'label'   => 'Recherche…',
            'pill'    => 'Recherche de source…',
            'detail'  => 'Ajouté à Radarr, recherche en cours…',
            'icon'    => 'fa-magnifying-glass',
            'active'  => true,
        ]);
    } else {
        $msg = $add['data'][0]['errorMessage'] ?? ('Erreur lors de l’ajout à Radarr (HTTP ' . $add['code'] . ')');
        throw new Exception($msg);
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}