<?php
// modele/fiche.php - Détail TMDB d'un film ou d'une série, gardé en cache sur le disque.
// La fiche s'ouvre alors sans attendre TMDB (c'était le plus long avant que l'animation démarre).
require_once __DIR__ . '/cacheTmdb.php';

const FICHE_CACHE_DUREE = 86400; // 24 h : note, casting et saisons bougent peu
const FICHE_CACHE_MAX = 800;     // fiches gardées sur le disque (quelques centaines de Ko chacune au plus)

function cheminCacheFiche($type, $id) {
    return __DIR__ . "/../data/cache/fiche-$type-" . (int)$id . '.json';
}

// Renvoie le détail TMDB (tableau vide si TMDB ne répond pas et qu'aucun cache n'existe).
// $forcer : ignore un cache encore frais (sert au préchargement)
function ficheTmdb($type, $id, $forcer = false) {
    $type = $type === 'tv' ? 'tv' : 'movie';
    $fichier = cheminCacheFiche($type, $id);
    $cache = is_file($fichier) ? json_decode((string)@file_get_contents($fichier), true) : null;
    if ($cache && !$forcer && time() - filemtime($fichier) < FICHE_CACHE_DUREE) return $cache;

    $json = @file_get_contents(urlFicheTmdb($type, $id), false, stream_context_create(['http' => ['timeout' => 6]]));
    $api = $json ? json_decode($json, true) : null;
    if (!$api || isset($api['status_code'])) return $cache ?: []; // TMDB en panne : la vieille version vaut mieux que rien

    tmdbEcrireCache($fichier, $json, 'fiche-*.json', FICHE_CACHE_MAX);
    return $api;
}

function urlFicheTmdb($type, $id) {
    return "https://api.themoviedb.org/3/$type/" . (int)$id . "?api_key=" . API_KEY
        . "&language=fr-FR&append_to_response=credits,images,videos&include_image_language=fr,en,null&include_video_language=fr,en";
}

// Met en cache plusieurs fiches en même temps (requêtes TMDB en parallèle : 12 fiches coûtent
// le temps de la plus lente, pas la somme). $items : [[type, id], ...]. Renvoie le nombre mis en cache.
function prechargerFichesTmdb(array $items) {
    $items = array_values($items);
    if (count($items) < 2 || !function_exists('curl_multi_init')) {
        foreach ($items as [$type, $id]) ficheTmdb($type, $id);
        return count($items);
    }
    $mh = curl_multi_init();
    $requetes = [];
    foreach ($items as [$type, $id]) {
        $type = $type === 'tv' ? 'tv' : 'movie';
        $ch = curl_init(urlFicheTmdb($type, $id));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 6]);
        curl_multi_add_handle($mh, $ch);
        $requetes[] = [$ch, $type, (int)$id];
    }
    do {
        $statut = curl_multi_exec($mh, $encours);
        if ($encours && curl_multi_select($mh, 1.0) === -1) usleep(10000);
    } while ($encours && $statut === CURLM_OK);

    $faits = 0;
    foreach ($requetes as [$ch, $type, $id]) {
        $json = curl_multi_getcontent($ch);
        $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200 && $json;
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        $api = $ok ? json_decode($json, true) : null;
        if (!$api || isset($api['status_code'])) continue;
        tmdbEcrireCache(cheminCacheFiche($type, $id), $json, 'fiche-*.json', FICHE_CACHE_MAX);
        $faits++;
    }
    curl_multi_close($mh);
    return $faits;
}
