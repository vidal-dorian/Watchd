<?php
// modele/securite.php - Réglages de sécurité communs (en plus des en-têtes de api.php et layout.php).
// Les erreurs PHP vont dans les journaux, jamais à l'écran : un warning peut afficher un chemin du
// serveur, voire l'URL d'un appel TMDB avec la clé d'API dedans (PHP affiche les erreurs par défaut).
ini_set('display_errors', '0');
ini_set('log_errors', '1');

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    // CSP limitée aux directives qui ne touchent pas aux scripts et styles en ligne des pages
    header("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; object-src 'none'; form-action 'self'");
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
        header('Strict-Transport-Security: max-age=2592000'); // 30 jours, jamais envoyé en HTTP
    }
}
