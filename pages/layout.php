<?php
// pages/layout.php - Helpers et gabarit commun à toutes les pages

function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function dureeFmt($min) {
    $min = (int)$min;
    return $min > 0 ? intdiv($min, 60) . 'h' . sprintf('%02d', $min % 60) : '';
}

function saisonsFmt($n) {
    $n = (int)$n;
    return $n > 0 ? $n . ' saison' . ($n > 1 ? 's' : '') : '';
}

function noteFmt($note) { return $note ? number_format((float)$note, 1, ',', '') : ''; }

function annee($date) { return substr($date ?? '', 0, 4); }

function imageTmdb($path, $taille = 'w342') {
    return $path ? "https://image.tmdb.org/t/p/$taille$path" : null;
}

function isExtended($titre) {
    return preg_match('/(version longue|extended|director|uncut|v\.l\.)/i', $titre);
}

// Nombre de notifications non lues pour le badge de la navigation (0 si la base n'est pas chargée)
function nbNotifsBadge() {
    global $pdo;
    if (!isset($pdo)) return 0;
    require_once __DIR__ . '/../modele/notifications.php';
    return nbNotificationsNonLues($pdo);
}

// Pastille de l'onglet actif : elle glisse d'un onglet à l'autre pendant la transition de page
function pastilleNav($actif, $cle) {
    if ($actif === $cle) echo '<span class="nav-pill" aria-hidden="true"></span>';
}

function badgeNotifs($nb) {
    if ($nb > 0) echo '<span class="nav-badge" aria-label="' . $nb . ' non lue' . ($nb > 1 ? 's' : '') . '">' . ($nb > 9 ? '9+' : $nb) . '</span>';
}

// Image d'affiche avec apparition en fondu une fois chargée
function imgAffiche($url, $alt = '') { ?>
    <img src="<?= e($url) ?>" alt="<?= e($alt) ?>" loading="lazy" decoding="async" onload="this.classList.add('is-loaded')">
<?php }

// $base : chemin vers la racine ('' depuis index.php, '../' depuis pages/)
// $actif : 'collection' | 'ajouter' | 'arrivees' | 'telechargements' | null
// $opts : 'classe' (classe du body), 'ambiance' (image du halo de fond), 'barre' (afficher la barre du haut)
function enTete($base, $titre, $actif, $opts = []) {
    $nbNotifs = nbNotifsBadge(); ?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#07070a">
    <title><?= e($titre) ?></title>
    <link rel="icon" href="<?= $base ?>favicon.ico" sizes="48x48">
    <link rel="icon" href="<?= $base ?>img/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="apple-touch-icon" href="<?= $base ?>img/apple-touch-icon.png">
    <link rel="manifest" href="<?= $base ?>manifest.webmanifest">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://image.tmdb.org">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- ?v= change à chaque modification du CSS : Cloudflare et le navigateur ne servent jamais une vieille version -->
    <link rel="stylesheet" href="<?= $base ?>css/app.css?v=<?= filemtime(__DIR__ . '/../css/app.css') ?>">
    <script>
        // localStorage peut être indisponible (navigation privée...) : on ne plante jamais dessus
        const store = {
            get(k) { try { return JSON.parse(localStorage.getItem(k)); } catch { return null; } },
            set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch {} },
            del(k) { try { localStorage.removeItem(k); } catch {} },
        };

        // Affiche liée à un lien vers une fiche : carte de la grille ou vignette d'une notification
        function afficheDuLien(lien) {
            return lien.closest('.card')?.querySelector('.poster') ?? lien.querySelector('.notif-visuel');
        }

        // Retour depuis la fiche : si la page a été rechargée (pas restaurée du cache), on retrouve
        // la carte d'où on venait pour que l'affiche reprenne sa place en douceur.
        // Pendant une transition, la carte est capturée sans ses pastilles (voir .vt-capture dans le CSS)
        const racine = document.documentElement;
        addEventListener('pageswap', e => { if (e.viewTransition) racine.classList.add('vt-capture'); });
        addEventListener('pagereveal', e => {
            racine.classList.toggle('vt-capture', !!e.viewTransition);
            e.viewTransition?.finished.finally(() => racine.classList.remove('vt-capture'));
        });

        addEventListener('pagereveal', e => {
            if (!e.viewTransition || window.navigation?.activation?.navigationType !== 'traverse') return;
            if (document.querySelector('.vt-poster')) return;
            let href = null;
            try { href = sessionStorage.getItem('vt-lien'); } catch {}
            if (!href) return;
            const lien = [...document.querySelectorAll('a[data-vt]')].find(a => a.getAttribute('href') === href);
            const affiche = lien && afficheDuLien(lien);
            if (!affiche) return;
            const r = affiche.getBoundingClientRect();
            if (r.bottom > 0 && r.top < innerHeight) affiche.classList.add('vt-poster');
        });

        function toast(message, erreur = false) {
            let zone = document.getElementById('toasts');
            if (!zone) {
                zone = document.createElement('div');
                zone.id = 'toasts';
                zone.className = 'toasts';
                zone.setAttribute('role', 'status');
                document.body.append(zone);
            }
            const t = document.createElement('div');
            t.className = 'toast' + (erreur ? ' is-err' : '');
            t.innerHTML = `<i class="fas ${erreur ? 'fa-circle-exclamation' : 'fa-circle-check'}"></i>`;
            t.append(message);
            zone.append(t);
            setTimeout(() => t.remove(), 3200);
        }
    </script>
</head>
<body class="<?= e($opts['classe'] ?? '') ?>">
<?php if (!empty($opts['ambiance'])): ?>
    <div class="ambiance" id="ambiance" style="background-image: url('<?= e($opts['ambiance']) ?>')" aria-hidden="true"></div>
<?php endif; ?>
<?php if ($opts['barre'] ?? true): ?>
<header class="topbar" id="topbar">
    <a href="<?= $base ?>index.php" class="logo" aria-label="Watchd, accueil">
        <img src="<?= $base ?>img/logo-64.png" alt="" width="32" height="32" class="logo-icon"><span class="logo-text">WATCHD</span>
    </a>
    <nav class="topnav" aria-label="Navigation principale">
        <a href="<?= $base ?>index.php" <?= $actif === 'collection' ? 'aria-current="page"' : '' ?>>
            <?php pastilleNav($actif, 'collection') ?><i class="fas fa-film"></i> Collection
        </a>
        <a href="<?= $base ?>pages/recherche.php" <?= $actif === 'ajouter' ? 'aria-current="page"' : '' ?>>
            <?php pastilleNav($actif, 'ajouter') ?><i class="fas fa-plus"></i> Ajouter
        </a>
        <a href="<?= $base ?>pages/notifications.php" <?= $actif === 'arrivees' ? 'aria-current="page"' : '' ?>>
            <?php pastilleNav($actif, 'arrivees') ?><i class="fas fa-bell"></i> Arrivées<?php badgeNotifs($nbNotifs) ?>
        </a>
        <a href="<?= $base ?>pages/telechargements.php" <?= $actif === 'telechargements' ? 'aria-current="page"' : '' ?>>
            <?php pastilleNav($actif, 'telechargements') ?><i class="fas fa-download"></i> Téléchargements
        </a>
    </nav>
</header>
<?php endif;
}

function piedDePage($base, $actif, $nav = true) {
    $nbNotifs = nbNotifsBadge(); ?>
<?php if ($nav): ?>
<nav class="bottomnav" aria-label="Navigation principale">
    <a href="<?= $base ?>index.php" <?= $actif === 'collection' ? 'aria-current="page"' : '' ?>>
        <?php pastilleNav($actif, 'collection') ?><i class="fas fa-film"></i><span>Collection</span>
    </a>
    <a href="<?= $base ?>pages/recherche.php" <?= $actif === 'ajouter' ? 'aria-current="page"' : '' ?>>
        <?php pastilleNav($actif, 'ajouter') ?><i class="fas fa-plus"></i><span>Ajouter</span>
    </a>
    <a href="<?= $base ?>pages/notifications.php" <?= $actif === 'arrivees' ? 'aria-current="page"' : '' ?>>
        <?php pastilleNav($actif, 'arrivees') ?><i class="fas fa-bell"></i><span>Arrivées</span><?php badgeNotifs($nbNotifs) ?>
    </a>
    <a href="<?= $base ?>pages/telechargements.php" class="nav-icone" aria-label="Téléchargements" <?= $actif === 'telechargements' ? 'aria-current="page"' : '' ?>>
        <?php pastilleNav($actif, 'telechargements') ?><i class="fas fa-download"></i>
    </a>
</nav>
<?php endif; ?>
<script>
    {
        // Barre du haut en verre dès qu'on défile ; barre de recherche collante qui se cache
        // quand on descend et revient quand on remonte (mobile)
        const topbar = document.getElementById('topbar');
        const toolbar = document.querySelector('.toolbar');
        const repere = document.createElement('div');
        toolbar?.before(repere);
        let dernierY = scrollY;
        const majBarres = () => {
            const y = scrollY;
            topbar?.classList.toggle('scrolled', y > 8);
            if (toolbar) {
                const haut = parseFloat(getComputedStyle(toolbar).top) || 0;
                toolbar.classList.toggle('is-stuck', repere.getBoundingClientRect().top < haut + 1);
                if (Math.abs(y - dernierY) > 6) {
                    toolbar.classList.toggle('is-hidden', y > dernierY && y > 400 && document.activeElement?.tagName !== 'INPUT');
                    dernierY = y;
                }
            }
        };
        addEventListener('scroll', majBarres, { passive: true });
        majBarres();

        // La pastille de notification ne fait son « pop » que si le nombre a changé depuis la page précédente
        const badges = document.querySelectorAll('.nav-badge');
        const nbBadge = badges[0]?.textContent ?? '';
        let nbAvant = null;
        try { nbAvant = sessionStorage.getItem('nb-badge'); sessionStorage.setItem('nb-badge', nbBadge); } catch {}
        if (nbBadge && nbBadge !== nbAvant) badges.forEach(b => b.classList.add('is-nouveau'));

        // L'affiche cliquée « s'envole » vers la fiche (View Transitions, navigateurs compatibles).
        // Un seul élément peut porter le nom à la fois, sinon le navigateur annule la transition.
        document.addEventListener('click', e => {
            const lien = e.target.closest('a');
            if (!lien) return;
            document.querySelectorAll('.vt-poster').forEach(el => el.classList.remove('vt-poster'));
            if (!lien.matches('[data-vt]')) return;
            const affiche = afficheDuLien(lien);
            affiche?.classList.add('vt-poster');
            // On commence à charger la grande affiche de la fiche pendant que le serveur répond
            const img = affiche?.querySelector('img');
            if (img?.src.includes('/w342/')) new Image().src = img.src.replace('/w342/', '/w780/');
            try { sessionStorage.setItem('vt-lien', lien.getAttribute('href')); } catch {}
        });
    }
</script>
</body>
</html>
<?php }
