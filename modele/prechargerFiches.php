<?php
// modele/prechargerFiches.php - Met en cache le détail TMDB des fiches qu'on risque d'ouvrir
// (affiches visibles à l'écran, affiche survolée). GET ?f=movie:123,tv:456 (12 au plus)
// Les fiches manquantes sont demandées à TMDB en parallèle.
header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
require_once __DIR__ . '/fiche.php';

$aCharger = [];
foreach (array_slice(explode(',', (string)($_GET['f'] ?? '')), 0, 12) as $item) {
    [$type, $id] = array_pad(explode(':', $item), 2, 0);
    $type = $type === 'tv' ? 'tv' : 'movie';
    $id = (int)$id;
    if ($id <= 0) continue;
    $fichier = cheminCacheFiche($type, $id);
    if (is_file($fichier) && time() - filemtime($fichier) < FICHE_CACHE_DUREE) continue;
    $aCharger[$type . ':' . $id] = [$type, $id]; // sans doublons
}
echo json_encode(['success' => true, 'charges' => $aCharger ? prechargerFichesTmdb($aCharger) : 0]);
