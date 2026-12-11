<?php
// modele/suiviTelechargements.php - Notification « Téléchargé sur le NAS » pour chaque paquet
// JDownloader qui se termine. JDownloader ne prévient pas tout seul : Watchd regarde la liste
// de téléchargement de temps en temps (pas plus d'une fois par SUIVI_INTERVALLE) et compare
// avec ce qu'il a déjà vu.
//
// Qui déclenche la vérification ?
//   - n'importe quelle page de Watchd, en arrière-plan (modele/verifierTelechargements.php),
//   - la page Téléchargements à chaque rafraîchissement (modele/telechargements.php),
//   - facultatif, une tâche cron pour être prévenu même sans ouvrir Watchd :
//       */5 * * * *  php /chemin/vers/Watchd/modele/verifierTelechargements.php
//
// Sans doublon : chaque paquet a une clé « jdownloader:paquet:<uuid> » (colonne UNIQUE de
// notifications). Au tout premier passage, les paquets déjà terminés sont seulement mémorisés :
// sinon toute l'ancienne liste arriverait d'un coup en notifications.
//
// Ces notifications contiennent des noms de fichiers du NAS : elles ne s'affichent qu'aux
// appareils connectés à la page Téléchargements (voir NOTIFS_SOURCES_PRIVEES dans notifications.php).
require_once __DIR__ . '/jdownloader.php';
require_once __DIR__ . '/notifications.php';

const SUIVI_FICHIER = __DIR__ . '/../data/jdownloader_suivi.json';
const SUIVI_INTERVALLE = 60;   // secondes entre deux vérifications déclenchées par les pages
const SUIVI_SOURCE = 'jdownloader';

// Paquets de la liste de téléchargement : [uuid => ['nom', 'fini', 'taille', 'fichiers']]
// Doc des champs : https://my.jdownloader.org/developers/ (downloadsV2/queryPackages)
function jdPaquets() {
    $paquets = jdAppel('downloadsV2/queryPackages', [[
        'bytesTotal' => true, 'childCount' => true, 'finished' => true, 'saveTo' => true,
        'maxResults' => -1, 'startAt' => 0,
    ]]);
    $sortie = [];
    foreach ((array)$paquets as $p) {
        $uuid = (string)($p['uuid'] ?? '');
        if ($uuid === '') continue;
        $sortie[$uuid] = [
            'nom'      => trim((string)($p['name'] ?? '')) ?: 'Téléchargement',
            'fini'     => !empty($p['finished']),
            'taille'   => (int)($p['bytesTotal'] ?? 0),
            'fichiers' => (int)($p['childCount'] ?? 0),
            'dossier'  => (string)($p['saveTo'] ?? ''),
        ];
    }
    return $sortie;
}

function tailleLisible($octets) {
    $unites = ['o', 'Ko', 'Mo', 'Go', 'To'];
    $i = 0;
    $v = (float)$octets;
    while ($v >= 1024 && $i < count($unites) - 1) { $v /= 1024; $i++; }
    return number_format($v, $i >= 3 ? 1 : 0, ',', ' ') . ' ' . $unites[$i];
}

/**
 * Crée une notification par paquet terminé depuis la dernière fois.
 * $forcer = false : ne fait rien si la dernière vérification date de moins de SUIVI_INTERVALLE.
 * $paquets : liste déjà lue (sinon on interroge JDownloader).
 * Renvoie le nombre de nouvelles notifications. Ne lève jamais d'exception : si JDownloader ne
 * répond pas, on réessaiera au prochain passage.
 */
function verifierTelechargementsTermines(PDO $pdo, $forcer = false, $paquets = null) {
    if (!jdConfigure()) return 0;

    // Verrou : deux pages ouvertes en même temps ne vérifient pas en double
    $f = @fopen(SUIVI_FICHIER, 'c+');
    if (!$f) return 0;
    if (!flock($f, LOCK_EX | ($forcer ? 0 : LOCK_NB))) { fclose($f); return 0; }

    $etat = json_decode((string)stream_get_contents($f), true);
    $init = is_array($etat) && !empty($etat['init']);
    $connus = $init ? array_fill_keys((array)($etat['connus'] ?? []), true) : [];
    $nouvelles = 0;

    if ($forcer || !$init || time() - (int)($etat['date'] ?? 0) >= SUIVI_INTERVALLE) {
        try {
            if ($paquets === null) $paquets = jdPaquets();
            $finis = [];
            foreach ($paquets as $uuid => $p) {
                if (!$p['fini']) continue;
                $finis[$uuid] = true;
                if (!$init || isset($connus[$uuid])) continue;  // premier passage ou déjà notifié

                $details = [];
                if ($p['taille'] > 0) $details[] = tailleLisible($p['taille']);
                if ($p['fichiers'] > 1) $details[] = $p['fichiers'] . ' fichiers';
                $dossier = basename(rtrim(str_replace('\\', '/', $p['dossier']), '/'));
                if ($dossier !== '' && $dossier !== $p['nom']) $details[] = 'dans ' . $dossier;

                if (ajouterNotification($pdo, [
                    'type'    => 'telechargement',
                    'source'  => SUIVI_SOURCE,
                    'titre'   => $p['nom'],
                    'message' => 'Téléchargé sur le NAS' . ($details ? ' · ' . implode(' · ', $details) : ''),
                    'cle'     => SUIVI_SOURCE . ':paquet:' . $uuid,
                ])) $nouvelles++;
            }
            // On ne garde que les paquets encore dans la liste : le fichier reste petit.
            // Un paquet retiré puis revenu ne renotifie pas : sa clé existe déjà en base.
            $etat = ['init' => true, 'date' => time(), 'connus' => array_keys($finis)];
        } catch (Exception $e) {
            // JDownloader injoignable : on note quand même l'heure pour ne pas ralentir chaque page
            $etat = ['init' => $init, 'date' => time(), 'connus' => array_keys($connus), 'erreur' => $e->getMessage()];
        }
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, json_encode($etat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($f);
    }

    flock($f, LOCK_UN);
    fclose($f);
    return $nouvelles;
}
