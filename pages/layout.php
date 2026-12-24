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
    // Un chemin TMDB ressemble à /AbCd1234.jpg : tout le reste est refusé (il finit dans des src et des url(...))
    return $path && preg_match('#^/[A-Za-z0-9._-]+$#', (string)$path) ? "https://image.tmdb.org/t/p/$taille$path" : null;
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
    <img src="<?= e($url) ?>" alt="<?= e($alt) ?>" loading="lazy" decoding="async"
         onload="this.classList.add('is-loaded'); this.parentNode.classList.remove('is-attente')" onerror="this.parentNode.classList.remove('is-attente')">
<?php }

// $base : chemin vers la racine ('' depuis index.php, '../' depuis pages/)
// $actif : 'collection' | 'ajouter' | 'arrivees' | 'telechargements' | null
// $opts : 'classe' (classe du body), 'ambiance' (image du halo de fond), 'barre' (afficher la barre du haut),
//         'precharger' (liste de [url, media] d'images à télécharger en priorité)
function enTete($base, $titre, $actif, $opts = []) {
    if (!headers_sent()) {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');  // pas d'affichage de Watchd dans un cadre d'un autre site (clickjacking)
        header('Referrer-Policy: strict-origin-when-cross-origin');
    }
    $nbNotifs = nbNotifsBadge(); ?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
    <meta name="theme-color" content="#07070a">
    <title><?= e($titre) ?></title>
    <link rel="icon" href="<?= $base ?>favicon.ico" sizes="48x48">
    <link rel="icon" href="<?= $base ?>img/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="apple-touch-icon" href="<?= $base ?>img/apple-touch-icon.png">
    <link rel="manifest" href="<?= $base ?>manifest.webmanifest">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://image.tmdb.org">
<?php foreach ($opts['precharger'] ?? [] as [$href, $media]): // grandes images à télécharger dès le début ?>
    <link rel="preload" as="image" href="<?= e($href) ?>"<?= $media ? ' media="' . e($media) . '"' : '' ?> fetchpriority="high">
<?php endforeach; ?>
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

        // Affiche liée à un lien vers une fiche : carte de la grille, vignette d'une notification
        // ou grande image du carrousel (PC)
        function afficheDuLien(lien) {
            return lien.closest('.card')?.querySelector('.poster') ?? lien.querySelector('.notif-visuel')
                ?? lien.closest('.hero-slide')?.querySelector('.hero-bg');
        }

        // Safari ignore user-scalable=no pour le pincement : on annule le geste lui-même
        addEventListener('gesturestart', e => e.preventDefault());

        const racine = document.documentElement;
        const RACINE = '<?= $base ?>'; // chemin vers la racine du site depuis cette page
        const calme = matchMedia('(prefers-reduced-motion: reduce)').matches;
        // Collection modifiée ailleurs (fiche, recherche...) : une page revenue par « retour » (cache du
        // navigateur ou bfcache) afficherait un état périmé, par exemple la pastille verte d'un film retiré.
        // On compare l'heure de la dernière modification à l'heure où cette page a été générée.
        let pageAJour = <?= (int) round(microtime(true) * 1000) ?>;
        function noterModif() { pageAJour = Date.now(); store.set('watchd_modifie', pageAJour); }
        addEventListener('pageshow', e => {
            const retour = e.persisted || performance.getEntriesByType?.('navigation')[0]?.type === 'back_forward';
            if (retour && (store.get('watchd_modifie') || 0) > pageAJour) location.reload();
        });

        // Retour arrière : la page ne rejoue pas ses animations d'entrée
        if (performance.getEntriesByType?.('navigation')[0]?.type === 'back_forward') racine.classList.add('is-retour');
        // Générique : une fois par visite (ouverture de l'app), seulement sur les pages avec la barre du haut
        try {
            if (!sessionStorage.getItem('generique')) {
                sessionStorage.setItem('generique', '1');
                if (<?= ($opts['barre'] ?? true) ? 'true' : 'false' ?> && !calme) racine.classList.add('avec-generique');
            }
        } catch {}

        // Retour depuis la fiche : si la page a été rechargée (pas restaurée du cache), on retrouve
        // la carte d'où on venait pour que l'affiche reprenne sa place en douceur.
        // Pendant une transition, la carte est capturée sans ses pastilles (voir .vt-capture dans le CSS)
        addEventListener('pageswap', e => { if (e.viewTransition) racine.classList.add('vt-capture'); });
        addEventListener('pagereveal', e => {
            racine.classList.toggle('vt-capture', !!e.viewTransition);
            e.viewTransition?.finished.finally(() => racine.classList.remove('vt-capture'));
        });

        // Plongée dans l'affiche : la page de départ avance avec la carte (même mouvement, même courbe),
        // comme une caméra qui entre dans l'affiche. Décalage et zoom qui amènent la carte plein écran.
        function plongee(r) {
            return {
                ox: r.left + r.width / 2, oy: r.top + r.height / 2,
                dx: innerWidth / 2 - (r.left + r.width / 2), dy: innerHeight / 2 - (r.top + r.height / 2),
                s: Math.min(6, Math.max(innerWidth / r.width, innerHeight / r.height)),
            };
        }
        function poserPlongee(p) {
            racine.style.setProperty('--vt-ox', p.ox + 'px');
            racine.style.setProperty('--vt-oy', p.oy + 'px');
            racine.style.setProperty('--vt-dx', p.dx + 'px');
            racine.style.setProperty('--vt-dy', p.dy + 'px');
            racine.style.setProperty('--vt-s', p.s);
        }

        addEventListener('pagereveal', e => {
            if (!e.viewTransition) return;
            const type = window.navigation?.activation?.navigationType
                ?? performance.getEntriesByType('navigation')[0]?.type;
            // Aller vers une fiche : les mesures viennent de la page d'où l'on part
            if (document.body.classList.contains('page-detail')) {
                // Arrivée depuis la fiche voisine (glissement) : l'image est déjà à l'écran, simple fondu
                let g = 0;
                try { g = +sessionStorage.getItem('vt-glisse'); sessionStorage.removeItem('vt-glisse'); } catch {}
                if (g && Date.now() - g < 5000) {
                    racine.classList.add('vt-glisse');
                    e.viewTransition.finished.finally(() => racine.classList.remove('vt-glisse'));
                    return;
                }
                let p = null;
                try { p = JSON.parse(sessionStorage.getItem('vt-plongee')); sessionStorage.removeItem('vt-plongee'); } catch {}
                if (p && Date.now() - p.t < 8000 && type !== 'traverse' && type !== 'back_forward') {
                    poserPlongee(p);
                    racine.classList.add('vt-plongee');
                    e.viewTransition.finished.finally(() => racine.classList.remove('vt-plongee'));
                }
                return;
            }
            // Retour depuis une fiche : on retrouve la carte, l'affiche reprend sa place et la page recule avec elle
            if (type !== 'traverse' && type !== 'back_forward') return;
            let href = null;
            try { href = sessionStorage.getItem('vt-lien'); } catch {}
            if (!href) return;
            // Le même film peut être dans une rangée et dans la grille : on reprend celui d'où l'on venait
            let zone = null;
            try { zone = document.getElementById(sessionStorage.getItem('vt-zone') || ''); } catch {}
            const trouver = racineRecherche => [...racineRecherche.querySelectorAll('a[data-vt]')].find(a => a.getAttribute('href') === href);
            const lien = (zone && trouver(zone)) || trouver(document);
            const affiche = lien && afficheDuLien(lien);
            if (!affiche) return;
            const r = affiche.getBoundingClientRect();
            if (r.bottom <= 0 || r.top >= innerHeight) return;
            if (!document.querySelector('.vt-poster')) affiche.classList.add('vt-poster');
            poserPlongee(plongee(r));
            racine.classList.add('vt-ressortie');
            e.viewTransition.finished.finally(() => racine.classList.remove('vt-ressortie'));
        });

        // Halo de couleur derrière la page : l'image réduite à une vignette, floutée et saturée ici une fois
        // pour toutes. Gardé pour la visite : au changement de page il est là tout de suite.
        function calculerHalo(img) {
            const l = 64, h = Math.max(1, Math.round(64 * img.naturalHeight / img.naturalWidth));
            const toile = document.createElement('canvas');
            toile.width = l; toile.height = h;
            const ctx = toile.getContext('2d', { willReadFrequently: true });
            ctx.drawImage(img, 0, 0, l, h);
            const image = ctx.getImageData(0, 0, l, h), px = image.data;
            // Trois moyennes glissantes de 5 px dans chaque sens : très proche d'un flou gaussien
            const passe = (n, m, pas, saut) => {
                const ligne = new Float32Array(n);
                for (let j = 0; j < m; j++) for (let c = 0; c < 3; c++) {
                    const o = j * saut + c;
                    for (let i = 0; i < n; i++) {
                        let somme = 0;
                        for (let k = -2; k <= 2; k++) somme += px[o + Math.max(0, Math.min(n - 1, i + k)) * pas];
                        ligne[i] = somme / 5;
                    }
                    for (let i = 0; i < n; i++) px[o + i * pas] = ligne[i];
                }
            };
            for (let t = 0; t < 3; t++) { passe(l, h, 4, l * 4); passe(h, l, l * 4, 4); }
            for (let i = 0; i < px.length; i += 4) {
                const gris = 0.213 * px[i] + 0.715 * px[i + 1] + 0.072 * px[i + 2];
                for (let c = 0; c < 3; c++) px[i + c] = gris + (px[i + c] - gris) * 1.7;
            }
            ctx.putImageData(image, 0, 0);
            return toile.toDataURL();
        }
        async function poserHalo(el, url) {
            let halo = null;
            try { halo = sessionStorage.getItem('halo:' + url); } catch {}
            if (!halo) {
                try {
                    const img = new Image();
                    img.crossOrigin = 'anonymous';
                    img.src = url;
                    await img.decode();
                    halo = calculerHalo(img);
                } catch { // image illisible par le script : flou en CSS, comme avant
                    halo = url;
                    el.classList.add('is-brut');
                }
                if (halo !== url) try { sessionStorage.setItem('halo:' + url, halo); } catch {}
            }
            el.style.setProperty('--halo', `url("${halo}")`);
        }

        // Reflet de chargement : seulement sur les affiches visibles et pas encore chargées
        const guetteur = 'IntersectionObserver' in window && !calme && new IntersectionObserver(entrees => {
            for (const e of entrees) {
                const img = e.target.querySelector(':scope > img');
                e.target.classList.toggle('is-attente', e.isIntersecting && !!img && !img.complete);
                if (!img || img.complete) guetteur.unobserve(e.target);
            }
        });
        function guetterAffiches(racineRecherche) {
            if (guetteur) racineRecherche.querySelectorAll('img[loading="lazy"]:not(.is-loaded)').forEach(img => {
                if (!img.complete && img.parentNode.matches('.poster, .notif-visuel')) guetteur.observe(img.parentNode);
            });
        }

        // Vague : les cartes visibles se dressent l'une après l'autre, en diagonale depuis le coin en haut à gauche
        function vague(cartes, base = 0) {
            if (calme) return;
            const items = [];
            for (const c of cartes) {
                if (c.hidden) continue;
                const r = c.getBoundingClientRect();
                if (r.top > innerHeight) break;
                if (r.bottom > 0 && r.width) items.push([c, r]);
            }
            const xs = [...new Set(items.map(([, r]) => Math.round(r.left)))].sort((a, b) => a - b);
            const ys = [...new Set(items.map(([, r]) => Math.round(r.top)))].sort((a, b) => a - b);
            let fin = 0;
            const jeton = Symbol();
            // Relance les cartes déjà en vague : un seul recalcul de la page pour toutes, pas un par carte
            const dejaEnVague = items.filter(([c]) => c.classList.contains('en-vague'));
            dejaEnVague.forEach(([c]) => c.classList.remove('en-vague'));
            if (dejaEnVague.length) void document.body.offsetWidth;
            items.forEach(([c, r]) => {
                const delai = base + xs.indexOf(Math.round(r.left)) * 0.06 + ys.indexOf(Math.round(r.top)) * 0.09;
                fin = Math.max(fin, delai);
                c.style.setProperty('--vague', delai.toFixed(3) + 's');
                c.classList.add('en-vague');
                c.vague = jeton;
            });
            setTimeout(() => items.forEach(([c]) => c.vague === jeton && c.classList.remove('en-vague')), (fin + 1.2) * 1000);
        }
        // Préchargement : le serveur met en cache le détail TMDB des fiches qu'on va sans doute ouvrir,
        // pour qu'elles s'ouvrent (et que l'animation démarre) sans attendre TMDB
        const fichesDemandees = new Set();
        function prechargerFiches(liens) {
            const f = [];
            for (const a of liens) {
                const u = new URL(a.href, location.href);
                if (!u.pathname.endsWith('detailFilm.php')) continue;
                const cle = (u.searchParams.get('type') === 'tv' ? 'tv' : 'movie') + ':' + (+u.searchParams.get('id'));
                if (fichesDemandees.has(cle) || f.length >= 12) continue;
                fichesDemandees.add(cle);
                f.push(cle);
            }
            if (f.length) fetch(RACINE + 'modele/prechargerFiches.php?f=' + f.join(',')).catch(() => {});
        }
        // Liens vers une fiche visibles à l'écran
        function liensVisibles(racineLiens = document) {
            return [...racineLiens.querySelectorAll('a[data-vt]')].filter(a => {
                const r = a.getBoundingClientRect();
                return r.width && r.bottom > 0 && r.top < innerHeight;
            });
        }

        // L'affiche ajoutée s'envole vers l'onglet Collection
        function envoler(source) {
            if (calme || !source) return;
            const img = source.querySelector('img');
            const cible = [...document.querySelectorAll('.bottomnav a, .topnav a')]
                .find(a => a.getAttribute('href').endsWith('index.php') && a.getClientRects().length);
            if (!img || !cible) return;
            const a = source.getBoundingClientRect();
            const b = (cible.querySelector('i') ?? cible).getBoundingClientRect();
            const vol = document.createElement('div');
            vol.className = 'vol';
            vol.style.cssText = `left:${a.left}px;top:${a.top}px;width:${a.width}px;height:${a.height}px`;
            const carte = document.createElement('img');
            carte.src = img.currentSrc || img.src;
            carte.alt = '';
            vol.append(carte);
            document.body.append(vol);
            const dx = b.left + b.width / 2 - (a.left + a.width / 2);
            const dy = b.top + b.height / 2 - (a.top + a.height / 2);
            const s = Math.max(b.width, 20) / a.width;
            const duree = 820;
            // Deux mouvements séparés (horizontal régulier, vertical qui monte puis plonge) : trajectoire en arc
            vol.animate([{ transform: 'none' }, { transform: `translateX(${dx}px)` }],
                { duration: duree, easing: 'cubic-bezier(0.4, 0, 0.6, 1)', fill: 'forwards' });
            carte.animate([
                { transform: 'none', opacity: 1 },
                { transform: `translateY(${Math.min(-70, dy * 0.2 - 90)}px) scale(${0.5 + s / 2}) rotate(-8deg)`, opacity: 1, offset: 0.4 },
                { transform: `translateY(${dy}px) scale(${s}) rotate(6deg)`, opacity: 0.2 },
            ], { duration: duree, easing: 'cubic-bezier(0.45, 0, 0.55, 1)', fill: 'forwards' }).finished.then(() => {
                vol.remove();
                cible.animate([{ transform: 'scale(1)' }, { transform: 'scale(1.16)' }, { transform: 'scale(1)' }],
                    { duration: 420, easing: 'cubic-bezier(0.3, 1.5, 0.5, 1)' });
            });
        }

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
<?php if ($opts['barre'] ?? true): ?>
    <div class="generique" aria-hidden="true" onanimationend="if (event.target === this) this.remove()">
        <div class="generique-contenu">
            <img src="<?= $base ?>img/logo-64.png" alt="" width="64" height="64" class="generique-logo">
            <span class="generique-texte"><?php foreach (str_split('WATCHD') as $i => $l) echo "<span style=\"--l:$i\">$l</span>"; ?></span>
        </div>
        <span class="generique-faisceau"></span>
    </div>
<?php endif; ?>
<?php if (!empty($opts['ambiance'])): ?>
    <div class="ambiance" id="ambiance" data-url="<?= e($opts['ambiance']) ?>" aria-hidden="true"></div>
    <script>{ const a = document.getElementById('ambiance'); a.classList.add('ambiance-entre'); poserHalo(a, a.dataset.url).then(() => a.classList.remove('ambiance-entre')); }</script>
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
    <a href="<?= $base ?>pages/telechargements.php" <?= $actif === 'telechargements' ? 'aria-current="page"' : '' ?>>
        <?php pastilleNav($actif, 'telechargements') ?><i class="fas fa-download"></i><span>Téléchargements</span>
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
        let dernierY = scrollY, haut = 0, barresPrevues = false;
        // Hauteur où la barre se colle : ne change qu'avec la taille de la fenêtre
        const mesurerBarres = () => { if (toolbar) haut = parseFloat(getComputedStyle(toolbar).top) || 0; };
        const majBarres = () => {
            barresPrevues = false;
            const y = scrollY;
            topbar?.classList.toggle('scrolled', y > 8);
            racine.classList.toggle('defile', y > 8);
            if (toolbar) {
                const colle = repere.getBoundingClientRect().top < haut + 1;
                toolbar.classList.toggle('is-stuck', colle);
                // On ne cache la barre que lorsqu'elle est collée en haut : tant qu'elle est encore à sa
                // place dans la page (sous le carrousel et les rangées), la décaler la ferait passer
                // par-dessus le titre « Ma collection » et les statistiques
                if (!colle) { toolbar.classList.remove('is-hidden'); dernierY = y; }
                else if (Math.abs(y - dernierY) > 6) {
                    toolbar.classList.toggle('is-hidden', y > dernierY && y > 400 && document.activeElement?.tagName !== 'INPUT');
                    dernierY = y;
                }
            }
        };
        // Une seule mise à jour par image affichée, même si le défilement envoie plusieurs événements
        addEventListener('scroll', () => { if (!barresPrevues) { barresPrevues = true; requestAnimationFrame(majBarres); } }, { passive: true });
        addEventListener('resize', () => { mesurerBarres(); majBarres(); });
        mesurerBarres();
        majBarres();

        // La pastille de notification ne fait son « pop » que si le nombre a changé depuis la page précédente
        const badges = document.querySelectorAll('.nav-badge');
        const nbBadge = badges[0]?.textContent ?? '';
        let nbAvant = null;
        try { nbAvant = sessionStorage.getItem('nb-badge'); sessionStorage.setItem('nb-badge', nbBadge); } catch {}
        if (nbBadge && nbBadge !== nbAvant) badges.forEach(b => b.classList.add('is-nouveau'));

<?php if (defined('JDOWNLOADER_URL') && JDOWNLOADER_URL !== ''): ?>
        // Téléchargements JDownloader terminés : vérification en arrière-plan (le serveur ne
        // regarde vraiment qu'une fois par minute), puis badge mis à jour sans recharger la page
        const majBadge = nb => {
            const texte = nb > 9 ? '9+' : String(nb);
            document.querySelectorAll('a[href$="pages/notifications.php"]').forEach(lien => {
                let b = lien.querySelector('.nav-badge');
                if (!nb) { b?.remove(); return; }
                if (b?.textContent === texte) return;
                if (!b) { b = document.createElement('span'); b.className = 'nav-badge'; lien.append(b); }
                b.textContent = texte;
                b.setAttribute('aria-label', nb + ' non lue' + (nb > 1 ? 's' : ''));
                b.classList.remove('is-nouveau'); void b.offsetWidth; b.classList.add('is-nouveau');
            });
            try { sessionStorage.setItem('nb-badge', nb ? texte : ''); } catch {}
        };
        (window.requestIdleCallback ?? (f => setTimeout(f, 1000)))(() => {
            fetch(RACINE + 'modele/verifierTelechargements.php', { method: 'POST', cache: 'no-store' })
                .then(r => r.ok ? r.json() : null)
                .then(d => { if (d?.nouvelles > 0) majBadge(d.nonLues); })
                .catch(() => {});
        }, { timeout: 3000 });
<?php endif; ?>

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
            try {
                sessionStorage.setItem('vt-lien', lien.getAttribute('href'));
                sessionStorage.setItem('vt-zone', lien.closest('.rangee, #grille, .hero')?.id ?? '');
                // Films voisins (même rangée, grille filtrée ou carrousel) : sur la fiche, on glisse de l'un à l'autre
                const groupe = lien.closest('.rangee-piste, .grid, .hero');
                if (groupe && lien.dataset.affiche !== undefined) {
                    const voisins = [...groupe.querySelectorAll('a[data-vt][data-affiche]')]
                        .filter(a => !a.closest('[hidden]'))
                        .map(a => ({ h: a.href, r: a.getAttribute('href'), p: a.dataset.affiche, f: a.dataset.fond }));
                    sessionStorage.setItem('vt-voisins', JSON.stringify(voisins));
                } else sessionStorage.removeItem('vt-voisins');
                if (affiche) sessionStorage.setItem('vt-plongee', JSON.stringify({ ...plongee(affiche.getBoundingClientRect()), t: Date.now() }));
            } catch {}
        });
    }

    guetterAffiches(document);

    const baseEntree = racine.classList.contains('avec-generique') ? 0.95 : 0;
    if (!racine.classList.contains('is-retour')) vague(document.querySelectorAll('#grille > .card, #resultats .grid > .card'), baseEntree);

    // Cartes plus bas dans la page : elles se dressent juste avant d'entrer à l'écran
    if (!calme && 'IntersectionObserver' in window && !racine.classList.contains('is-retour')) {
        const io = new IntersectionObserver(entrees => {
            for (const e of entrees) {
                if (!e.isIntersecting) continue;
                io.unobserve(e.target);
                e.target.style.setProperty('--vague', '0s');
                e.target.classList.add('en-vague');
                setTimeout(() => e.target.classList.remove('en-vague'), 1200);
            }
        }, { rootMargin: '0px 0px 80px 0px' });
        document.querySelectorAll('#grille > .card').forEach(c => {
            const r = c.getBoundingClientRect();
            if (c.hidden || r.top > innerHeight + 80) io.observe(c); // celles déjà à l'écran ont eu leur vague
        });
    }

    // Fiches visibles préchargées une fois la page posée ; sur PC, aussi celle qu'on survole
    (window.requestIdleCallback ?? (f => setTimeout(f, 800)))(() => prechargerFiches(liensVisibles()), { timeout: 2000 });
    document.addEventListener('pointerover', e => {
        if (e.pointerType !== 'mouse') return;
        const lien = e.target.closest?.('a[data-vt]') ?? e.target.closest?.('.card')?.querySelector('a[data-vt]');
        if (lien) prechargerFiches([lien]);
    }, { passive: true });

    // PC : l'affiche survolée s'incline vers la souris, avec un reflet de lumière (façon écran d'accueil Apple TV)
    if (!calme && matchMedia('(hover: hover) and (pointer: fine)').matches) {
        let survolee = null, cadre = null, sx = 0, sy = 0, prevu = 0;
        const lacher = () => {
            cancelAnimationFrame(prevu); prevu = 0;
            survolee?.classList.remove('is-tilt'); survolee = cadre = null;
        };
        const incliner = () => {
            prevu = 0;
            // Mesuré une fois par survol, sur la carte (fixe) et pas sur l'affiche : inclinée et agrandie,
            // elle changeait de cadre à chaque image, ce qui la faisait trembler sous la souris
            if (!cadre) {
                const r = survolee.closest('.card').getBoundingClientRect();
                cadre = { x: r.left, y: r.top, l: r.width, h: survolee.offsetHeight };
            }
            const borner = v => Math.max(-0.5, Math.min(0.5, v)).toFixed(3);
            survolee.style.setProperty('--tx', borner((sx - cadre.x) / cadre.l - 0.5));
            survolee.style.setProperty('--ty', borner((sy - cadre.y) / cadre.h - 0.5));
            survolee.classList.add('is-tilt');
        };
        document.addEventListener('pointermove', e => {
            const p = e.target.closest?.('.card .poster');
            if (p !== survolee) lacher();
            if (!p) return;
            survolee = p; sx = e.clientX; sy = e.clientY;
            prevu ||= requestAnimationFrame(incliner);
        }, { passive: true });
        document.addEventListener('scroll', () => { cadre = null; }, { passive: true, capture: true });
        document.addEventListener('pointerdown', lacher);
        racine.addEventListener('pointerleave', lacher);
    }
</script>
</body>
</html>
<?php }
