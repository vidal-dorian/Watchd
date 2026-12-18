<?php
// modele/webhookRadarr.php - Reçoit le webhook « On Import » de Radarr et crée une notification
// « arrivé dans ta bibliothèque ». Lecture seule : Watchd ne renvoie rien à Radarr.
//
// Côté Radarr : Settings > Connect > + > Webhook
//   - Notification Triggers : cocher seulement « On Import »
//   - URL    : https://watchd.dorianvidal.com/modele/webhookRadarr.php?token=<RADARR_WEBHOOK_TOKEN>
//   - Method : POST
// Côté Watchd : ajouter dans secrets.php
//   define('RADARR_WEBHOOK_TOKEN', '...'); // générer avec : php -r "echo bin2hex(random_bytes(24));"
//
// Format du JSON envoyé par Radarr (eventType 'Download' = import terminé) :
// https://github.com/Radarr/Radarr/blob/develop/src/NzbDrone.Core/Notifications/Webhook/WebhookImportPayload.cs
require_once __DIR__ . '/connexionBd.php';
require_once __DIR__ . '/notifications.php';
header('Content-Type: application/json; charset=utf-8');

function repondre(int $code, array $corps) {
    http_response_code($code);
    echo json_encode($corps);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    repondre(405, ['success' => false, 'message' => 'POST attendu']);
}

// Ce fichier est accessible depuis Internet : sans le bon jeton, n'importe qui pourrait créer
// de fausses notifications. hash_equals compare en temps constant (pas d'attaque par chronométrage).
if (!defined('RADARR_WEBHOOK_TOKEN') || RADARR_WEBHOOK_TOKEN === '') {
    repondre(503, ['success' => false, 'message' => 'RADARR_WEBHOOK_TOKEN absent de secrets.php']);
}
if (!hash_equals(RADARR_WEBHOOK_TOKEN, (string)($_GET['token'] ?? ''))) {
    repondre(403, ['success' => false, 'message' => 'Jeton invalide']);
}

$payload = json_decode(file_get_contents('php://input'), true);
if (!is_array($payload)) {
    repondre(400, ['success' => false, 'message' => 'JSON invalide']);
}

$evenement = $payload['eventType'] ?? '';

// Bouton « Test » de Radarr : on crée une notification pour vérifier que toute la chaîne marche
if ($evenement === 'Test') {
    ajouterNotification($pdo, [
        'type'    => 'test',
        'source'  => 'radarr',
        'titre'   => 'Radarr est bien connecté',
        'message' => 'Les prochains films importés apparaîtront ici.',
    ]);
    repondre(200, ['success' => true, 'message' => 'Test reçu']);
}

// Tout autre événement est ignoré, mais avec un 200 pour que Radarr ne le compte pas en erreur
if ($evenement !== 'Download') {
    repondre(200, ['success' => true, 'message' => "Événement $evenement ignoré"]);
}

// Une mise à niveau (meilleure qualité d'un film déjà présent) n'est pas une nouvelle arrivée
if (!empty($payload['isUpgrade'])) {
    repondre(200, ['success' => true, 'message' => 'Mise à niveau ignorée']);
}

$film = $payload['movie'] ?? [];
$tmdbId = (int)($film['tmdbId'] ?? 0);
$titre = trim((string)($film['title'] ?? ''));
if ($titre === '') {
    repondre(400, ['success' => false, 'message' => 'Film sans titre']);
}

// Affiche : celle de la collection Watchd si le film y est (titre FR), sinon celle envoyée par Radarr
$stmt = $pdo->prepare("SELECT titre, poster_path, 'a_voir' AS statut FROM films_a_voir WHERE type = 'movie' AND tmdb_id = ?
                       UNION ALL SELECT titre, poster_path, 'vu' FROM films_vus WHERE type = 'movie' AND tmdb_id = ?");
$stmt->execute([$tmdbId, $tmdbId]);
$local = $stmt->fetch() ?: null;

$image = null;
if (!empty($local['poster_path'])) {
    $image = 'https://image.tmdb.org/t/p/w342' . $local['poster_path'];
} else {
    foreach ($film['images'] ?? [] as $img) {
        if (($img['coverType'] ?? '') === 'poster' && !empty($img['remoteUrl']) && preg_match('#^https://#i', $img['remoteUrl'])) { $image = $img['remoteUrl']; break; }
    }
}

$annee = !empty($film['year']) ? ' (' . (int)$film['year'] . ')' : '';
$messages = [
    'a_voir' => 'Il était dans ta liste à voir : il est prêt pour ce soir.',
    'vu'     => 'Déjà vu : de quoi le revoir.',
];
$message = $messages[$local['statut'] ?? ''] ?? 'Nouveau dans ta bibliothèque.';

$nouvelle = ajouterNotification($pdo, [
    'type'       => 'arrivee',
    'source'     => 'radarr',
    'titre'      => ($local['titre'] ?? $titre) . $annee,
    'message'    => $message,
    'media_type' => $tmdbId ? 'movie' : null,
    'tmdb_id'    => $tmdbId ?: null,
    'image'      => $image,
    // Un fichier = une arrivée : si Radarr renvoie le même webhook, pas de doublon
    'cle'        => 'radarr:import:' . (int)($payload['movieFile']['id'] ?? 0) . ':' . $tmdbId,
]);

repondre(200, ['success' => true, 'message' => $nouvelle ? 'Notification créée' : 'Déjà notifié']);
