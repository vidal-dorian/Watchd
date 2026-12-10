<?php
// modele/acces.php - Mot de passe des pages sensibles (téléchargements).
// Watchd est public sur Internet : sans cette protection, n'importe qui pourrait faire télécharger
// ce qu'il veut à JDownloader, sur le NAS et avec ta connexion.
//
// Côté Watchd : ajouter dans secrets.php l'empreinte (jamais le mot de passe en clair) :
//   define('TELECHARGEMENTS_MOT_DE_PASSE', '$2y$10$...');
//   générée avec : php -r "echo password_hash('ton mot de passe', PASSWORD_DEFAULT), PHP_EOL;"
//   (guillemets simples dans secrets.php : l'empreinte contient des $)
//
// Pas de session PHP : après connexion, un cookie signé (expiration + HMAC) prouve qu'on connaît
// le mot de passe. Changer le mot de passe déconnecte donc tous les appareils.

const ACCES_COOKIE = 'watchd_dl';
const ACCES_DUREE = 30 * 86400; // reste connecté 30 jours sur l'appareil

function accesConfigure() {
    return defined('TELECHARGEMENTS_MOT_DE_PASSE') && TELECHARGEMENTS_MOT_DE_PASSE !== '';
}

function accesSignature($expiration) {
    return hash_hmac('sha256', 'telechargements|' . $expiration, TELECHARGEMENTS_MOT_DE_PASSE);
}

function accesAutorise() {
    if (!accesConfigure()) return false;
    $parts = explode('.', (string)($_COOKIE[ACCES_COOKIE] ?? ''), 2);
    if (count($parts) !== 2 || !ctype_digit($parts[0]) || (int)$parts[0] < time()) return false;
    return hash_equals(accesSignature($parts[0]), $parts[1]);
}

function accesHttps() {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';  // derrière Cloudflare
}

function accesPoserCookie($valeur, $expiration) {
    setcookie(ACCES_COOKIE, $valeur, [
        'expires'  => $expiration,
        'path'     => '/',
        'secure'   => accesHttps(),
        'httponly' => true,
        'samesite' => 'Strict',  // jamais envoyé depuis un autre site : protège aussi des requêtes forgées
    ]);
}

// Renvoie true si le mot de passe est bon (et pose le cookie)
function accesConnexion($motDePasse) {
    if (!accesConfigure()) return false;
    if (!password_verify((string)$motDePasse, TELECHARGEMENTS_MOT_DE_PASSE)) {
        sleep(1); // ralentit les essais en série
        return false;
    }
    $expiration = time() + ACCES_DUREE;
    accesPoserCookie($expiration . '.' . accesSignature($expiration), $expiration);
    return true;
}

function accesDeconnexion() {
    accesPoserCookie('', time() - 3600);
}
