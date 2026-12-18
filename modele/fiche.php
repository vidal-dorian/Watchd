<?php
// modele/fiche.php - Détail TMDB d'un film ou d'une série, gardé en cache sur le disque.
// La fiche s'ouvre alors sans attendre TMDB (c'était le plus long avant que l'animation démarre).
require_once __DIR__ . '/../secrets.php';
require_once __DIR__ . '/securite.php';

const FICHE_CACHE_DUREE = 86400; // 24 h : note, casting et saisons bougent peu
// Garde-fous : ces fonctions sont joignables par n'importe quel visiteur (fiche ?id=..., préchargement).
// Sans limite, une boucle sur des milliers d'ids remplirait le disque du Pi et martèlerait TMDB.
const FICHE_APPELS_PAR_MINUTE = 60; // appels TMDB « à froid » au plus, tous visiteurs confondus
const FICHE_CACHE_MAX = 600;        // fichiers gardés ; au-delà, les plus anciens sont supprimés

function cheminCacheFiche($type, $id) {
    return __DIR__ . "/../data/cache/fiche-$type-" . (int)$id . '.json';
}

// Compte un appel TMDB dans la minute en cours. Renvoie false si le quota est atteint.
function ficheBudgetAppel() {
    $dossier = __DIR__ . '/../data/cache';
    if (!is_dir($dossier)) @mkdir($dossier, 0775, true);
    $f = @fopen($dossier . '/budget.txt', 'c+');
    if (!$f) return true; // pas de compteur possible : on ne bloque pas le propriétaire
    flock($f, LOCK_EX);
    [$minute, $n] = array_map('intval', array_pad(explode(' ', (string)stream_get_contents($f)), 2, 0));
    $maintenant = intdiv(time(), 60);
    if ($minute !== $maintenant) { $minute = $maintenant; $n = 0; }
    $ok = $n < FICHE_APPELS_PAR_MINUTE;
    if ($ok) $n++;
    ftruncate($f, 0); rewind($f); fwrite($f, "$minute $n");
    flock($f, LOCK_UN); fclose($f);
    return $ok;
}

// Supprime les fiches les plus anciennes quand le cache dépasse FICHE_CACHE_MAX
function ficheNettoyerCache() {
    $fichiers = glob(__DIR__ . '/../data/cache/fiche-*.json') ?: [];
    if (count($fichiers) <= FICHE_CACHE_MAX) return;
    usort($fichiers, fn($a, $b) => filemtime($a) <=> filemtime($b));
    foreach (array_slice($fichiers, 0, count($fichiers) - FICHE_CACHE_MAX + 50) as $vieux) @unlink($vieux);
}

// Renvoie le détail TMDB (tableau vide si TMDB ne répond pas et qu'aucun cache n'existe).
// $forcer : ignore un cache encore frais (sert au préchargement)
function ficheTmdb($type, $id, $forcer = false) {
    $type = $type === 'tv' ? 'tv' : 'movie';
    $id = (int)$id;
    if ($id <= 0 || $id > 2147483647) return [];
    $fichier = cheminCacheFiche($type, $id);
    $cache = is_file($fichier) ? json_decode((string)@file_get_contents($fichier), true) : null;
    if ($cache && !$forcer && time() - filemtime($fichier) < FICHE_CACHE_DUREE) return $cache;

    if (!ficheBudgetAppel()) return $cache ?: []; // trop d'appels à froid : on sert l'ancienne version (ou rien)

    $url = "https://api.themoviedb.org/3/$type/" . (int)$id . "?api_key=" . API_KEY
        . "&language=fr-FR&append_to_response=credits,images,videos&include_image_language=fr,en,null&include_video_language=fr,en";
    $json = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 6]]));
    $api = $json ? json_decode($json, true) : null;
    if (!$api || isset($api['status_code'])) return $cache ?: []; // TMDB en panne : la vieille version vaut mieux que rien

    if (!is_dir(dirname($fichier))) @mkdir(dirname($fichier), 0775, true);
    @file_put_contents($fichier, $json, LOCK_EX);
    ficheNettoyerCache();
    return $api;
}
