<?php
// modele/radarr.php - Dialogue et suivi d'état avec l'API Radarr (v3)
require_once __DIR__ . '/connexionBd.php';
header('Content-Type: application/json; charset=utf-8');

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$tmdbId = (int)($input['tmdb_id'] ?? 0);
$action = $input['action'] ?? 'status';

if (!$tmdbId) {
    echo json_encode(['success' => false, 'message' => 'ID TMDB manquant']);
    exit;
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

    // 1. Déjà téléchargé et importé sur le NAS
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

    // 2. Vérifier la file de téléchargement (client torrent/usenet)
    $queueRes = radarrApi('/queue/details?movieId=' . $movieId);
    $items = $queueRes['data']['records'] ?? $queueRes['data'] ?? [];
    $q = is_array($items) ? ($items[0] ?? null) : null;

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

        // En cours de téléchargement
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

    // 3. Vérifier si une recherche automatique tourne actuellement sur Radarr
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

    // 4. Dans Radarr, pas dans la file, pas de recherche active -> rien trouvé pour l'instant
    if (empty($existant['isAvailable'])) {
        return [
            'state'  => 'empty',
            'label'  => 'Pas sorti',
            'pill'   => 'Surveillé (pas encore sorti)',
            'detail' => 'Radarr surveille ce film et le lancera dès sa sortie',
            'icon'   => 'fa-calendar-clock',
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
    $check = radarrApi('/movie?tmdbId=' . $tmdbId);
    $existant = $check['data'][0] ?? null;

    if ($action === 'status') {
        echo json_encode(array_merge(true, analyserEtatRadarr($existant)));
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
    if ($add['code'] >= 200 && $add['code'] < 300) {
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
        $msg = $add['data'][0]['errorMessage'] ?? 'Erreur lors de l’ajout à Radarr';
        throw new Exception($msg);
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}