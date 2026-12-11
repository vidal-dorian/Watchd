<?php
// modele/prechargerFiches.php - Met en cache le détail TMDB des fiches qu'on risque d'ouvrir
// (affiches visibles à l'écran, affiche survolée). GET ?f=movie:123,tv:456 (12 au plus)
header('Content-Type: application/json');
require_once __DIR__ . '/fiche.php';

$faits = 0;
foreach (array_slice(explode(',', $_GET['f'] ?? ''), 0, 12) as $item) {
    [$type, $id] = array_pad(explode(':', $item), 2, 0);
    if ((int)$id <= 0) continue;
    $fichier = cheminCacheFiche($type === 'tv' ? 'tv' : 'movie', $id);
    if (is_file($fichier) && time() - filemtime($fichier) < FICHE_CACHE_DUREE) continue;
    ficheTmdb($type, $id);
    $faits++;
}
echo json_encode(['success' => true, 'charges' => $faits]);
