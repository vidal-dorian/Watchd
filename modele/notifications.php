<?php
// modele/notifications.php - Fonctions communes aux notifications (« arrivées récentes »).
// Toute source d'événements (webhook Radarr, une future tâche cron, une action dans Watchd...)
// passe par ajouterNotification() : la page et le badge n'ont pas à savoir d'où ça vient.

/**
 * Crée une notification. Renvoie true si elle est nouvelle, false si la clé existait déjà.
 * $n : type, source, titre (obligatoires), message, media_type, tmdb_id, image, cle (facultatifs)
 */
function ajouterNotification(PDO $pdo, array $n): bool {
    $stmt = $pdo->prepare("INSERT OR IGNORE INTO notifications
        (type, source, titre, message, media_type, tmdb_id, image, cle)
        VALUES (:type, :source, :titre, :message, :media_type, :tmdb_id, :image, :cle)");
    $stmt->execute([
        'type'       => $n['type'],
        'source'     => $n['source'],
        'titre'      => $n['titre'],
        'message'    => $n['message'] ?? null,
        'media_type' => $n['media_type'] ?? null,
        'tmdb_id'    => $n['tmdb_id'] ?? null,
        'image'      => $n['image'] ?? null,
        'cle'        => $n['cle'] ?? null, // NULL n'entre jamais en conflit avec UNIQUE
    ]);
    return $stmt->rowCount() > 0;
}

function nbNotificationsNonLues(PDO $pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE lu = 0")->fetchColumn();
}

function dernieresNotifications(PDO $pdo, int $limite = 100): array {
    $stmt = $pdo->prepare("SELECT * FROM notifications ORDER BY date_creation DESC, id DESC LIMIT ?");
    $stmt->bindValue(1, $limite, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function marquerNotificationsLues(PDO $pdo): void {
    $pdo->exec("UPDATE notifications SET lu = 1 WHERE lu = 0");
}
