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

// Limite les essais en série : au-delà de ACCES_ESSAIS_MAX échecs en ACCES_FENETRE secondes (tous visiteurs
// confondus), on refuse même le bon mot de passe jusqu'à la fin de la fenêtre. Le sleep(1) seul n'arrête pas
// des essais lancés en parallèle. Un appareil déjà connecté garde son cookie : il n'est pas concerné.
const ACCES_ESSAIS_MAX = 10;
const ACCES_FENETRE = 600;
const ACCES_ECHECS_FICHIER = __DIR__ . '/../data/acces_echecs.json';

// $ajouter : enregistre un échec. Renvoie le nombre d'échecs récents.
function accesEchecs($ajouter = false) {
    $f = @fopen(ACCES_ECHECS_FICHIER, 'c+');
    if (!$f) return 0;
    flock($f, LOCK_EX);
    $liste = json_decode((string)stream_get_contents($f), true);
    $limite = time() - ACCES_FENETRE;
    $liste = array_values(array_filter(is_array($liste) ? $liste : [], fn($t) => is_int($t) && $t > $limite));
    if ($ajouter) $liste[] = time();
    ftruncate($f, 0); rewind($f); fwrite($f, json_encode($liste));
    flock($f, LOCK_UN); fclose($f);
    return count($liste);
}

function accesBloque() {
    return accesEchecs() >= ACCES_ESSAIS_MAX;
}

// Renvoie true si le mot de passe est bon (et pose le cookie)
function accesConnexion($motDePasse) {
    if (!accesConfigure()) return false;
    if (accesBloque()) { sleep(1); return false; }
    if (!password_verify((string)$motDePasse, TELECHARGEMENTS_MOT_DE_PASSE)) {
        accesEchecs(true);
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
