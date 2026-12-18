<?php
// modele/securite.php - Réglages de sécurité communs : en-têtes HTTP, erreurs PHP, requêtes POST légitimes.
// Inclus par connexionBd.php et fiche.php : toute page ou action de Watchd passe donc par ici.

// Les erreurs PHP vont dans les journaux, jamais à l'écran : un warning peut afficher un chemin du
// serveur, voire l'URL d'un appel TMDB avec la clé d'API dedans.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');                       // pas de Watchd dans la page d'un autre site (clickjacking)
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    // CSP volontairement limitée aux directives sans risque pour les scripts/styles en ligne des pages
    header("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; object-src 'none'; form-action 'self'");
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
        header('Strict-Transport-Security: max-age=2592000');    // 30 jours
    }
}

// Refuse une requête qui vient d'un autre site (CSRF) : les navigateurs récents envoient
// Sec-Fetch-Site, que JavaScript ne peut pas falsifier. Renvoie false si la requête est suspecte.
function requeteMemeSite(): bool {
    $site = strtolower($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
    return $site === '' || $site === 'same-origin' || $site === 'none';
}

// Erreur interne : le détail va dans les journaux, le visiteur ne reçoit pas le message de l'exception
// (il peut contenir une requête SQL ou un chemin du serveur)
function journaliserErreur(Throwable $e): void {
    error_log('[Watchd] ' . get_class($e) . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}
