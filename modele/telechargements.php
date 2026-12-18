<?php
// modele/telechargements.php - API JSON de la page Téléchargements (pages/telechargements.php).
//   GET  : état de JDownloader + liens à valider + liste de téléchargement
//   POST : {"action": "...", ...} voir le switch plus bas
// Réservé à qui a le mot de passe (modele/acces.php). Ne supprime jamais de fichier sur le NAS :
// « retirer » enlève seulement la ligne de la liste de JDownloader.
require_once __DIR__ . '/../secrets.php';
require_once __DIR__ . '/acces.php';
require_once __DIR__ . '/jdownloader.php';
require_once __DIR__ . '/connexionBd.php';
require_once __DIR__ . '/suiviTelechargements.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function repondre(int $code, array $corps) {
    http_response_code($code);
    echo json_encode($corps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!requeteMemeSite()) repondre(403, ['success' => false, 'message' => 'Requête refusée']);
if (!accesAutorise()) repondre(401, ['success' => false, 'message' => 'Connexion requise']);

// Liens collés : un par ligne (ou séparés par des espaces), http(s) seulement
function lireLiens($texte) {
    $liens = [];
    foreach (preg_split('/\s+/', (string)$texte, -1, PREG_SPLIT_NO_EMPTY) as $l) {
        if (strlen($l) > 2000 || !preg_match('#^https?://#i', $l) || !filter_var($l, FILTER_VALIDATE_URL)) continue;
        $liens[$l] = true;  // sans doublons
    }
    return array_slice(array_keys($liens), 0, 50);
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        // La page est ouverte : c'est le bon moment pour repérer les paquets terminés (au plus 1 fois/min)
        verifierTelechargementsTermines($pdo);
        repondre(200, [
            'success'         => true,
            'joignable'       => true,
        ] + jdEtat() + [
            'aValider'        => jdLiensAValider(),
            'telechargements' => jdTelechargements(),
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') repondre(405, ['success' => false, 'message' => 'GET ou POST attendu']);
    // Un formulaire d'un autre site ne peut pas envoyer de JSON sans l'accord du navigateur
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        repondre(415, ['success' => false, 'message' => 'JSON attendu']);
    }
    $req = json_decode(file_get_contents('php://input'), true);
    if (!is_array($req)) repondre(400, ['success' => false, 'message' => 'JSON invalide']);
    $ids = jdIds($req['ids'] ?? []);
    // Avant de retirer quoi que ce soit de la liste, on note ce qui est terminé : sinon un paquet
    // fini puis retiré dans la même minute ne serait jamais notifié
    if (in_array($req['action'] ?? '', ['retirer', 'nettoyer'], true)) verifierTelechargementsTermines($pdo, true);

    switch ($req['action'] ?? '') {
        case 'ajouter':
            $liens = lireLiens($req['liens'] ?? '');
            if (!$liens) repondre(400, ['success' => false, 'message' => 'Aucun lien http(s) valide']);
            $nom = trim(mb_substr((string)($req['paquet'] ?? ''), 0, 120));
            jdAjouterLiens($liens, $nom, !empty($req['demarrer']));
            $n = count($liens);
            repondre(200, ['success' => true, 'message' => $n . ' lien' . ($n > 1 ? 's' : '') . ' envoyé' . ($n > 1 ? 's' : '') . ' à JDownloader']);

        case 'lancer':  // à valider -> liste de téléchargement, puis démarrage
            if (!$ids) repondre(400, ['success' => false, 'message' => 'Aucun lien choisi']);
            jdAppel('linkgrabberv2/moveToDownloadlist', [$ids, []]);
            jdAppel('downloadcontroller/start');
            repondre(200, ['success' => true, 'message' => 'Téléchargement lancé']);

        case 'retirerAValider':
            if (!$ids) repondre(400, ['success' => false, 'message' => 'Aucun lien choisi']);
            jdAppel('linkgrabberv2/removeLinks', [$ids, []]);
            repondre(200, ['success' => true, 'message' => 'Lien retiré']);

        case 'demarrer':
            jdAppel('downloadcontroller/start');
            jdAppel('downloadcontroller/pause', [false]);  // si on était en pause
            repondre(200, ['success' => true, 'message' => 'Téléchargements démarrés']);

        case 'pause':
            jdAppel('downloadcontroller/pause', [true]);
            repondre(200, ['success' => true, 'message' => 'En pause']);

        case 'arreter':
            jdAppel('downloadcontroller/stop');
            repondre(200, ['success' => true, 'message' => 'Téléchargements arrêtés']);

        case 'activer':  // pause / reprise d'un seul lien (un lien désactivé n'est pas téléchargé)
            if (!$ids) repondre(400, ['success' => false, 'message' => 'Aucun lien choisi']);
            jdAppel('downloadsV2/setEnabled', [!empty($req['valeur']), $ids, []]);
            repondre(200, ['success' => true, 'message' => !empty($req['valeur']) ? 'Lien réactivé' : 'Lien mis en pause']);

        case 'retirer':  // enlève de la liste, le fichier (même partiel) reste sur le NAS
            if (!$ids) repondre(400, ['success' => false, 'message' => 'Aucun lien choisi']);
            jdAppel('downloadsV2/removeLinks', [$ids, []]);
            repondre(200, ['success' => true, 'message' => 'Retiré de la liste (fichier conservé)']);

        case 'nettoyer':  // enlève les terminés de la liste, fichiers conservés
            jdAppel('downloadsV2/cleanup', [[], [], 'DELETE_FINISHED', 'REMOVE_LINKS_ONLY', 'ALL']);
            repondre(200, ['success' => true, 'message' => 'Terminés retirés de la liste']);

        default:
            repondre(400, ['success' => false, 'message' => 'Action inconnue']);
    }
} catch (JDownloaderInjoignable $e) {
    repondre(503, [
        'success'   => false,
        'joignable' => false,
        'message'   => 'JDownloader injoignable : NAS éteint, JDownloader fermé ou API locale désactivée.',
        'detail'    => $e->getMessage(),
    ]);
} catch (Exception $e) {
    repondre(502, ['success' => false, 'joignable' => true, 'message' => $e->getMessage()]);
}
