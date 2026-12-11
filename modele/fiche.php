<?php
// modele/fiche.php - Détail TMDB d'un film ou d'une série, gardé en cache sur le disque.
// La fiche s'ouvre alors sans attendre TMDB (c'était le plus long avant que l'animation démarre).
require_once __DIR__ . '/../secrets.php';

const FICHE_CACHE_DUREE = 86400; // 24 h : note, casting et saisons bougent peu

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

    $url = "https://api.themoviedb.org/3/$type/" . (int)$id . "?api_key=" . API_KEY
        . "&language=fr-FR&append_to_response=credits,images,videos&include_image_language=fr,en,null&include_video_language=fr,en";
    $json = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 6]]));
    $api = $json ? json_decode($json, true) : null;
    if (!$api || isset($api['status_code'])) return $cache ?: []; // TMDB en panne : la vieille version vaut mieux que rien

    if (!is_dir(dirname($fichier))) @mkdir(dirname($fichier), 0775, true);
    @file_put_contents($fichier, $json, LOCK_EX);
    return $api;
}
