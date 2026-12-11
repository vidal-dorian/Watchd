<?php
// pages/notifications.php - « Arrivées récentes » : tout ce qui est arrivé dernièrement
// (films importés par Radarr, paquets JDownloader terminés, et toute autre source qui appelle
// ajouterNotification()).
require_once __DIR__ . '/../modele/connexionBd.php';
require_once __DIR__ . '/../modele/notifications.php';
require_once __DIR__ . '/layout.php';

$notifs = dernieresNotifications($pdo);
// Ouvrir la page = tout lire. On a récupéré la liste AVANT, donc les nouveautés restent
// en surbrillance pendant cette visite, et le badge est déjà à zéro dans la navigation.
marquerNotificationsLues($pdo);

// « il y a 3 h », « hier », « 12 nov. » : plus parlant qu'une date brute
function quand($date) {
    // SQLite stocke CURRENT_TIMESTAMP en UTC
    $t = strtotime($date . ' UTC');
    $diff = time() - $t;
    if ($diff < 60) return "à l'instant";
    if ($diff < 3600) return 'il y a ' . intdiv($diff, 60) . ' min';
    if ($diff < 86400) return 'il y a ' . intdiv($diff, 3600) . ' h';
    if ($diff < 172800) return 'hier';
    if ($diff < 604800) return 'il y a ' . intdiv($diff, 86400) . ' jours';
    $mois = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
    return date('j', $t) . ' ' . $mois[date('n', $t) - 1] . (date('Y', $t) !== date('Y') ? ' ' . date('Y', $t) : '');
}

// Icône selon le type (un nouveau type de notification = une ligne ici)
$icones = ['arrivee' => 'fa-circle-down', 'test' => 'fa-plug-circle-check', 'telechargement' => 'fa-hard-drive'];

enTete('../', 'Arrivées - Watchd', 'arrivees');
?>

<header class="page-head">
    <p class="eyebrow">Notifications</p>
    <h1 class="page-title"><span class="ligne"><span>Arrivées récentes</span></span></h1>
</header>

<?php if (!$notifs): ?>
    <div class="empty">
        <i class="fas fa-bell"></i>
        <strong>Rien de neuf pour l'instant</strong>
        Les films qui arrivent dans ta bibliothèque et les téléchargements terminés sur le NAS apparaîtront ici.
    </div>
<?php else: ?>
    <ul class="notifs">
        <?php foreach ($notifs as $i => $n): ?>
            <?php
            $lien = $n['tmdb_id'] ? 'detailFilm.php?id=' . (int)$n['tmdb_id'] . '&type=' . ($n['media_type'] === 'tv' ? 'tv' : 'movie') : null;
            $vt = (bool)$lien;  // l'affiche s'envole vers la fiche
            if (!$lien && $n['source'] === 'jdownloader') $lien = 'telechargements.php';
            $balise = $lien ? 'a' : 'div';
            ?>
            <li style="--i: <?= min($i, 12) ?>">
                <<?= $balise ?> class="notif<?= $n['lu'] ? '' : ' is-new' ?>"<?= $lien ? ' href="' . e($lien) . '"' . ($vt ? ' data-vt' : '') : '' ?>>
                    <span class="notif-visuel">
                        <?php if ($n['image']): imgAffiche($n['image']); else: ?>
                            <i class="fas <?= $icones[$n['type']] ?? 'fa-bell' ?>"></i>
                        <?php endif; ?>
                    </span>
                    <span class="notif-texte">
                        <strong><?= e($n['titre']) ?></strong>
                        <?php if ($n['message']): ?><span><?= e($n['message']) ?></span><?php endif; ?>
                        <small><i class="fas <?= $icones[$n['type']] ?? 'fa-bell' ?>"></i> <?= e(quand($n['date_creation'])) ?></small>
                    </span>
                </<?= $balise ?>>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<?php piedDePage('../', 'arrivees'); ?>
