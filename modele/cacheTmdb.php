<?php
// modele/cacheTmdb.php - Petit cache disque pour les réponses TMDB (dossier data/cache, hors Git).
// Sert à la recherche et aux tendances ; les fiches ont leur propre cache dans modele/fiche.php.
require_once __DIR__ . '/../secrets.php';
require_once __DIR__ . '/securite.php';

const TMDB_CACHE_DOSSIER = __DIR__ . '/../data/cache';

// Garde au plus $max fichiers correspondant à $motif (les plus anciens partent en premier).
// Sans ça, n'importe qui pourrait remplir le disque du Pi en demandant des milliers de recherches
// ou de fiches différentes.
function tmdbElaguer($motif, $max) {
    $fichiers = glob(TMDB_CACHE_DOSSIER . '/' . $motif) ?: [];
    if (count($fichiers) <= $max) return;
    usort($fichiers, function ($a, $b) { return filemtime($a) <=> filemtime($b); });
    // On descend à 90 % du plafond pour ne pas élaguer à chaque écriture
    foreach (array_slice($fichiers, 0, count($fichiers) - (int)($max * 0.9)) as $f) @unlink($f);
}

function tmdbEcrireCache($fichier, $contenu, $motif, $max) {
    if (!is_dir(TMDB_CACHE_DOSSIER)) @mkdir(TMDB_CACHE_DOSSIER, 0775, true);
    @file_put_contents($fichier, $contenu, LOCK_EX);
    tmdbElaguer($motif, $max);
}

/**
 * GET TMDB mis en cache. $url ne contient pas la clé d'API (elle est ajoutée ici, et ne sert donc
 * jamais de nom de fichier). Renvoie le JSON brut, ou false si TMDB ne répond pas et qu'aucun
 * cache, même périmé, n'existe.
 */
function tmdbGetCache($url, $duree, $prefixe, $max = 200) {
    $fichier = TMDB_CACHE_DOSSIER . "/$prefixe-" . sha1($url) . '.json';
    $existe = is_file($fichier);
    if ($existe && time() - filemtime($fichier) < $duree) return (string)file_get_contents($fichier);

    $json = @file_get_contents($url . (strpos($url, '?') === false ? '?' : '&') . 'api_key=' . API_KEY, false,
        stream_context_create(['http' => ['timeout' => 6]]));
    $api = $json ? json_decode($json, true) : null;
    if (!is_array($api) || isset($api['status_code'])) {
        return $existe ? (string)file_get_contents($fichier) : false; // TMDB en panne : le vieux résultat vaut mieux que rien
    }
    tmdbEcrireCache($fichier, $json, "$prefixe-*.json", $max);
    return $json;
}
