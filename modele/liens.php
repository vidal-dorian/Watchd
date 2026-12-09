<?php
// modele/liens.php - Raccourcis vers d'autres services (NAS, box...) affichés dans Réglages.
// Ce ne sont que des liens : c'est le navigateur qui les ouvre, jamais le serveur de Watchd.

function tousLesLiens(PDO $pdo): array {
    return $pdo->query("SELECT * FROM liens ORDER BY ordre, id")->fetchAll();
}

/**
 * Nettoie et vérifie une saisie. Renvoie [nom, url] ou une chaîne d'erreur.
 * On n'accepte que http(s) : un lien « javascript: » serait exécuté au clic.
 */
function validerLien(string $nom, string $url) {
    $nom = trim($nom);
    $url = trim($url);
    if ($url !== '' && !preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) $url = 'http://' . $url; // « 192.168.1.35:5800 » suffit
    if ($nom === '') return 'Donne un nom au lien.';
    if (mb_strlen($nom) > 60) return 'Nom trop long (60 caractères max).';
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower(parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
        return 'Adresse invalide : elle doit commencer par http:// ou https://';
    }
    return [$nom, $url];
}

function ajouterLien(PDO $pdo, string $nom, string $url): void {
    $ordre = (int)$pdo->query("SELECT COALESCE(MAX(ordre), 0) + 1 FROM liens")->fetchColumn();
    $pdo->prepare("INSERT INTO liens (nom, url, ordre) VALUES (?, ?, ?)")->execute([$nom, $url, $ordre]);
}

function modifierLien(PDO $pdo, int $id, string $nom, string $url): void {
    $pdo->prepare("UPDATE liens SET nom = ?, url = ? WHERE id = ?")->execute([$nom, $url, $id]);
}

function supprimerLien(PDO $pdo, int $id): void {
    $pdo->prepare("DELETE FROM liens WHERE id = ?")->execute([$id]);
}
