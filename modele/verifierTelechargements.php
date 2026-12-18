<?php
// modele/verifierTelechargements.php - Regarde si des paquets JDownloader viennent de se terminer
// et crée leurs notifications (modele/suiviTelechargements.php).
//   - Web : appelé en arrière-plan par chaque page (pages/layout.php), en POST. Répond le nombre
//     de notifications non lues pour mettre le badge à jour sans recharger la page.
//     Au plus une vraie vérification par minute, quel que soit le nombre de visiteurs.
//   - Ligne de commande (cron) : php modele/verifierTelechargements.php  -> vérifie tout de suite.
require_once __DIR__ . '/connexionBd.php';
require_once __DIR__ . '/suiviTelechargements.php';

if (PHP_SAPI === 'cli') {
    $n = verifierTelechargementsTermines($pdo, true);
    echo $n . ' nouvelle' . ($n > 1 ? 's' : '') . " notification" . ($n > 1 ? 's' : '') . PHP_EOL;
    exit(0);
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!requeteMemeSite()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Requête refusée']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'POST attendu']);
    exit;
}

// La réponse ne contient que des nombres : rien de privé, même pour un visiteur non connecté
$nouvelles = verifierTelechargementsTermines($pdo);
echo json_encode(['success' => true, 'nouvelles' => $nouvelles, 'nonLues' => nbNotificationsNonLues($pdo)]);
