<?php
// modele/notifications.php - Fonctions communes aux notifications (« arrivées récentes »).
// Toute source d'événements (webhook Radarr, suivi de JDownloader, une action dans Watchd...)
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

// Sources dont les notifications sont privées : elles citent des fichiers du NAS, alors que
// Watchd est public. Seuls les appareils connectés à la page Téléchargements (modele/acces.php)
// les voient, dans la liste comme dans le badge.
const NOTIFS_SOURCES_PRIVEES = ['jdownloader'];

function voirNotifsPrivees(): bool {
    static $memo = null;
    if ($memo === null) {
        require_once __DIR__ . '/acces.php';
        $memo = accesAutorise();
    }
    return $memo;
}

// Condition SQL qui cache les sources privées à qui n'est pas connecté
function filtreNotifs(): string {
    if (voirNotifsPrivees()) return '1';
    return "source NOT IN ('" . implode("','", NOTIFS_SOURCES_PRIVEES) . "')";
}

function nbNotificationsNonLues(PDO $pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE lu = 0 AND " . filtreNotifs())->fetchColumn();
}

function dernieresNotifications(PDO $pdo, int $limite = 100): array {
    $stmt = $pdo->prepare("SELECT * FROM notifications WHERE " . filtreNotifs() . " ORDER BY date_creation DESC, id DESC LIMIT ?");
    $stmt->bindValue(1, $limite, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

// Ne marque lues que celles qu'on a pu voir
function marquerNotificationsLues(PDO $pdo): void {
    $pdo->exec("UPDATE notifications SET lu = 1 WHERE lu = 0 AND " . filtreNotifs());
}
