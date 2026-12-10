<?php
// modele/jdownloader.php - Pilote JDownloader 2 (sur le NAS) par son API locale, dite « Deprecated API ».
//
// Côté JDownloader : Paramètres > Paramètres avancés, chercher « deprecatedapi » :
//   - RemoteAPI: Deprecated Api Enabled      -> cocher
//   - RemoteAPI: Deprecated Api Port         -> 3128 (valeur par défaut)
//   - RemoteAPI: Deprecated Api Localhost Only (si présent) -> décocher, sinon seul le NAS lui-même peut l'appeler
//   puis redémarrer JDownloader. Test depuis un PC du réseau : http://192.168.1.35:3128/help
// Côté Watchd : ajouter dans secrets.php
//   define('JDOWNLOADER_URL', 'http://192.168.1.35:3128');
//
// Format d'un appel : GET /<module>/<méthode>?<param1>&<param2>..., chaque paramètre encodé en JSON
// puis en URL, dans l'ordre de la doc : https://my.jdownloader.org/developers/
// Cette API n'a ni mot de passe ni chiffrement : elle ne doit être joignable que depuis le réseau local.
// La page qui l'utilise (pages/telechargements.php) est protégée par modele/acces.php.

class JDownloaderInjoignable extends Exception {}

function jdConfigure() {
    return defined('JDOWNLOADER_URL') && JDOWNLOADER_URL !== '';
}

// Appelle une méthode de l'API. Renvoie la valeur « data » de la réponse.
// Lève JDownloaderInjoignable si JDownloader ne répond pas, Exception s'il répond une erreur.
function jdAppel($methode, array $params = []) {
    if (!jdConfigure()) throw new JDownloaderInjoignable('JDOWNLOADER_URL absent de secrets.php');
    if (!function_exists('curl_init')) throw new JDownloaderInjoignable('Extension PHP curl manquante');

    $url = rtrim(JDOWNLOADER_URL, '/') . '/' . $methode;
    if ($params) {
        $url .= '?' . implode('&', array_map(function ($p) {
            return rawurlencode(json_encode($p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }, $params));
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPGET        => true,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT => 2,  // NAS éteint ou JDownloader arrêté : on abandonne vite
        CURLOPT_TIMEOUT        => 8,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($body === false || $code === 0) throw new JDownloaderInjoignable($err ?: 'Pas de réponse');

    $json = json_decode($body, true);
    if ($code !== 200) {
        $type = is_array($json) ? ($json['type'] ?? '') : '';
        throw new Exception("JDownloader a répondu $code" . ($type ? " ($type)" : '') . " sur $methode");
    }
    // Réponse habituelle : {"data": ...}. On accepte aussi une valeur brute, par prudence.
    if (is_array($json) && array_key_exists('data', $json)) return $json['data'];
    return $json;
}

// Les identifiants JDownloader sont des entiers 64 bits : on les passe au navigateur en texte
// (JavaScript arrondit les très grands nombres) et on les relit ici en entiers.
function jdIds($liste) {
    $ids = [];
    foreach ((array)$liste as $id) {
        if (is_numeric($id) && ctype_digit((string)$id)) $ids[] = (int)$id;
    }
    return $ids;
}

// Ajoute des liens. $demarrer = true : JDownloader les envoie directement dans la liste de
// téléchargement et les lance ; false : ils restent « à valider » (LinkGrabber).
function jdAjouterLiens(array $liens, $nomPaquet = '', $demarrer = false) {
    $requete = [
        'links'          => implode("\n", $liens),
        'autostart'      => (bool)$demarrer,
        'deepDecrypt'    => false,
        'overwritePackagizerRules' => false,
    ];
    if ($nomPaquet !== '') $requete['packageName'] = $nomPaquet;
    return jdAppel('linkgrabberv2/addLinks', [$requete]);
}

// Liens analysés mais pas encore envoyés au téléchargement
function jdLiensAValider() {
    $liens = jdAppel('linkgrabberv2/queryLinks', [[
        'bytesTotal' => true, 'availability' => true, 'host' => true, 'status' => true,
        'maxResults' => -1, 'startAt' => 0,
    ]]);
    $sortie = [];
    foreach ((array)$liens as $l) {
        $sortie[] = [
            'id'           => (string)($l['uuid'] ?? ''),
            'paquet'       => (string)($l['packageUUID'] ?? ''),
            'nom'          => (string)($l['name'] ?? ''),
            'taille'       => (int)($l['bytesTotal'] ?? 0),
            'hote'         => (string)($l['host'] ?? ''),
            'disponibilite'=> (string)($l['availability'] ?? ''),  // ONLINE, OFFLINE, UNKNOWN, TEMP_UNKNOWN
        ];
    }
    return $sortie;
}

// Liste de téléchargement, avec progression
function jdTelechargements() {
    $liens = jdAppel('downloadsV2/queryLinks', [[
        'bytesLoaded' => true, 'bytesTotal' => true, 'status' => true, 'finished' => true,
        'running' => true, 'speed' => true, 'eta' => true, 'enabled' => true, 'host' => true,
        'skipped' => true, 'maxResults' => -1, 'startAt' => 0,
    ]]);
    $sortie = [];
    foreach ((array)$liens as $l) {
        $sortie[] = [
            'id'      => (string)($l['uuid'] ?? ''),
            'paquet'  => (string)($l['packageUUID'] ?? ''),
            'nom'     => (string)($l['name'] ?? ''),
            'charge'  => (int)($l['bytesLoaded'] ?? 0),
            'taille'  => (int)($l['bytesTotal'] ?? 0),
            'statut'  => (string)($l['status'] ?? ''),  // texte de JDownloader (« Terminé », « Connexion... »)
            'fini'    => !empty($l['finished']),
            'actif'   => !empty($l['running']),
            'active'  => !array_key_exists('enabled', $l) || !empty($l['enabled']),
            'vitesse' => (int)($l['speed'] ?? 0),
            'reste'   => (int)($l['eta'] ?? -1),       // secondes, -1 si inconnu
            'hote'    => (string)($l['host'] ?? ''),
        ];
    }
    return $sortie;
}

// État global : RUNNING, PAUSE, IDLE, STOPPED, STOPPING...
function jdEtat() {
    return [
        'etat'    => (string)jdAppel('downloadcontroller/getCurrentState'),
        'vitesse' => (int)jdAppel('downloadcontroller/getSpeedInBps'),
    ];
}
