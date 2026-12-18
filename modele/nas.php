<?php
// modele/nas.php - Badge « Sur le NAS » : quels films Radarr a déjà en fichier.
// Lecture seule : un unique GET /api/v3/movie, jamais d'ajout, de recherche ni de téléchargement.
// La liste est mise en cache dans data/ quelques minutes pour que les pages restent rapides.
// Si Radarr est injoignable, on se tait : pas de badge, pas d'erreur affichée.
// Utilise RADARR_URL et RADARR_API_KEY de secrets.php (déjà inclus par connexionBd.php).

const NAS_CACHE_FICHIER = __DIR__ . '/../data/nas_cache.json';
const NAS_CACHE_DUREE = 300;  // 5 min : la liste est rafraîchie au plus une fois toutes les 5 min
const NAS_REESSAI = 60;       // Radarr en panne : on ne réessaie qu'au bout d'1 min pour ne pas ralentir chaque page

// Renvoie [tmdbId => true] pour les films présents sur le NAS (tableau vide si inconnu)
function filmsSurNas() {
    static $memo = null;  // une seule lecture par requête, même avec plusieurs cartes
    if ($memo !== null) return $memo;

    if (!defined('RADARR_URL') || !defined('RADARR_API_KEY') || RADARR_URL === '' || RADARR_API_KEY === '') {
        return $memo = [];
    }

    $cache = is_file(NAS_CACHE_FICHIER) ? json_decode((string)@file_get_contents(NAS_CACHE_FICHIER), true) : null;
    $ids = is_array($cache['ids'] ?? null) ? $cache['ids'] : [];
    $age = time() - (int)($cache['date'] ?? 0);
    $delai = !empty($cache['echec']) ? NAS_REESSAI : NAS_CACHE_DUREE;
    if ($cache && $age < $delai) {
        return $memo = array_fill_keys($ids, true);
    }

    // On note tout de suite une tentative en cours : les visiteurs qui arrivent pendant l'appel
    // (jusqu'à 7 s) servent l'ancienne liste au lieu de lancer chacun leur propre appel à Radarr
    @file_put_contents(NAS_CACHE_FICHIER, json_encode(['date' => time(), 'echec' => true, 'ids' => $ids]), LOCK_EX);
    $frais = lireFilmsRadarr();
    if ($frais === null) {
        // Échec : on garde la dernière liste connue, et on note l'échec pour réessayer plus tard
        @file_put_contents(NAS_CACHE_FICHIER, json_encode(['date' => time(), 'echec' => true, 'ids' => $ids]), LOCK_EX);
        return $memo = array_fill_keys($ids, true);
    }

    @file_put_contents(NAS_CACHE_FICHIER, json_encode(['date' => time(), 'echec' => false, 'ids' => $frais]), LOCK_EX);
    return $memo = array_fill_keys($frais, true);
}

function estSurNas($tmdbId) {
    return isset(filmsSurNas()[(int)$tmdbId]);
}

// GET /api/v3/movie : liste des tmdbId dont le fichier existe (hasFile), ou null si Radarr ne répond pas
function lireFilmsRadarr() {
    if (!function_exists('curl_init')) return null;
    $ch = curl_init(rtrim(RADARR_URL, '/') . '/api/v3/movie');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPGET        => true,
        CURLOPT_HTTPHEADER     => ['X-Api-Key: ' . RADARR_API_KEY, 'Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT        => 5,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false || $code !== 200) return null;
    $films = json_decode($body, true);
    if (!is_array($films)) return null;

    $ids = [];
    foreach ($films as $f) {
        if (!empty($f['hasFile']) && !empty($f['tmdbId'])) $ids[] = (int)$f['tmdbId'];
    }
    return $ids;
}
