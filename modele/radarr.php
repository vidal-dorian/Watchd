<?php
// modele/radarr.php - Dialogue avec l'API Radarr (v3)
require_once __DIR__ . '/connexionBd.php';
header('Content-Type: application/json; charset=utf-8');

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$tmdbId = (int)($input['tmdb_id'] ?? 0);
$action = $input['action'] ?? 'add';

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

try {
    // 1. Vérifier si le film existe déjà dans Radarr
    $check = radarrApi('/movie?tmdbId=' . $tmdbId);
    $existant = $check['data'][0] ?? null;

    if ($action === 'status') {
        echo json_encode([
            'success'  => true,
            'exists'   => (bool)$existant,
            'hasFile'  => (bool)($existant['hasFile'] ?? false),
        ]);
        exit;
    }

    if ($existant) {
        // Déjà dans Radarr : on relance juste une recherche de release
        radarrApi('/command', 'POST', [
            'name'     => 'MoviesSearch',
            'movieIds' => [$existant['id']]
        ]);
        echo json_encode(['success' => true, 'message' => 'Recherche relancée sur Radarr']);
        exit;
    }

    // 2. Récupérer la fiche formatée depuis Radarr Lookup
    $lookup = radarrApi('/movie/lookup/tmdb?tmdbId=' . $tmdbId);
    if ($lookup['code'] !== 200 || empty($lookup['data'])) {
        throw new Exception('Film introuvable sur le lookup Radarr');
    }

    $movieData = $lookup['data'];
    $movieData['qualityProfileId'] = RADARR_QUALITY_PROFILE_ID;
    $movieData['rootFolderPath']   = RADARR_ROOT_FOLDER;
    $movieData['monitored']        = true;
    $movieData['addOptions']       = [
        'searchForMovie' => true
    ];

    // 3. Ajouter et lancer le téléchargement
    $add = radarrApi('/movie', 'POST', $movieData);
    if ($add['code'] >= 200 && $add['code'] < 300) {
        echo json_encode(['success' => true, 'message' => 'Ajouté à Radarr (recherche lancée)']);
    } else {
        $msg = $add['data'][0]['errorMessage'] ?? 'Erreur lors de l’ajout à Radarr';
        throw new Exception($msg);
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}