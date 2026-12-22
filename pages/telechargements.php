<?php
// pages/telechargements.php - Gestion des téléchargements de JDownloader (sur le NAS) :
// coller des liens directs (WeTransfer, Drive, Swiss Transfer...), suivre la progression,
// démarrer / mettre en pause / arrêter, retirer de la liste. Indépendant du catalogue de films.
// Les données passent par modele/telechargements.php (API JSON), protégé par mot de passe.
require_once __DIR__ . '/../modele/connexionBd.php';
require_once __DIR__ . '/../modele/acces.php';
require_once __DIR__ . '/../modele/jdownloader.php';
require_once __DIR__ . '/layout.php';

$erreurConnexion = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') === 'deconnexion') accesDeconnexion();
    elseif (!accesConnexion($_POST['mot_de_passe'] ?? '')) $erreurConnexion = true;
    if (!$erreurConnexion) {
        header('Location: telechargements.php', true, 303);  // recharger la page ne renverra pas le formulaire
        exit;
    }
}
$autorise = accesAutorise();

enTete('../', 'Téléchargements - Watchd', 'telechargements');
?>

<header class="page-head">
    <p class="eyebrow">NAS · JDownloader</p>
    <h1 class="page-title"><span class="ligne"><span>Téléchargements</span></span></h1>
</header>

<?php if (!accesConfigure() || !jdConfigure()): ?>
    <div class="empty">
        <i class="fas fa-screwdriver-wrench"></i>
        <strong>Pas encore configuré</strong>
        Ajoute <?= !accesConfigure() ? '<code>TELECHARGEMENTS_MOT_DE_PASSE</code>' : '' ?>
        <?= !accesConfigure() && !jdConfigure() ? 'et' : '' ?>
        <?= !jdConfigure() ? '<code>JDOWNLOADER_URL</code>' : '' ?> dans <code>secrets.php</code> sur le Pi
        (mode d'emploi en tête de <code>modele/acces.php</code> et <code>modele/jdownloader.php</code>).
    </div>

<?php elseif (!$autorise): ?>
    <form class="dl-login" method="post" action="telechargements.php">
        <i class="fas fa-lock"></i>
        <label for="mdp">Cette page commande le NAS : mot de passe requis.</label>
        <input id="mdp" name="mot_de_passe" type="password" autocomplete="current-password" required autofocus>
        <?php if ($erreurConnexion): ?><p class="dl-erreur">Mot de passe incorrect.</p><?php endif; ?>
        <button class="btn btn-primary" type="submit"><i class="fas fa-unlock"></i> Entrer</button>
    </form>

<?php else: ?>
    <div class="dl">
        <div class="dl-alerte" id="alerte" hidden>
            <i class="fas fa-plug-circle-xmark"></i>
            <span><strong id="alerteTitre">JDownloader injoignable</strong><span id="alerteTexte"></span></span>
        </div>

        <section class="dl-carte dl-barre" aria-label="Contrôles">
            <div class="dl-etat">
                <span class="dl-pastille" id="etat" data-etat="">…</span>
                <span class="dl-vitesse" id="vitesse"></span>
            </div>
            <div class="dl-boutons">
                <button class="btn btn-glass dl-btn" data-action="demarrer" title="Démarrer"><i class="fas fa-play"></i><span>Démarrer</span></button>
                <button class="btn btn-glass dl-btn" data-action="pause" title="Pause"><i class="fas fa-pause"></i><span>Pause</span></button>
                <button class="btn btn-glass dl-btn btn-danger" data-action="arreter" title="Arrêter"><i class="fas fa-stop"></i><span>Arrêter</span></button>
            </div>
        </section>

        <form class="dl-carte dl-ajout" id="formAjout">
            <label for="liens"><i class="fas fa-link"></i> Liens à télécharger <small>un par ligne</small></label>
            <textarea id="liens" rows="3" placeholder="https://we.tl/…&#10;https://drive.google.com/…" required></textarea>
            <input id="paquet" type="text" maxlength="120" placeholder="Nom du dossier (facultatif)">
            <div class="dl-ajout-bas">
                <label class="dl-case"><input type="checkbox" id="demarrer" checked> Lancer tout de suite</label>
                <button class="btn btn-primary" type="submit"><i class="fas fa-plus"></i> Ajouter</button>
            </div>
        </form>

        <section id="blocAValider" hidden>
            <div class="dl-titre">
                <h2>À valider <small id="nbAValider"></small></h2>
                <button class="btn btn-glass dl-btn" id="toutLancer"><i class="fas fa-play"></i><span>Tout lancer</span></button>
            </div>
            <ul class="dl-liste" id="aValider"></ul>
        </section>

        <section>
            <div class="dl-titre">
                <h2>Liste <small id="nbListe"></small></h2>
                <button class="btn btn-glass dl-btn" data-action="nettoyer" id="btnNettoyer" title="Retirer les terminés de la liste (les fichiers restent sur le NAS)"><i class="fas fa-broom"></i><span>Retirer les terminés</span></button>
            </div>
            <ul class="dl-liste" id="liste"></ul>
            <div class="empty" id="vide" hidden>
                <i class="fas fa-download"></i>
                <strong>Rien en cours</strong>
                Colle un lien plus haut pour lancer un téléchargement.
            </div>
        </section>

        <form method="post" action="telechargements.php" class="dl-deconnexion">
            <input type="hidden" name="action" value="deconnexion">
            <button type="submit"><i class="fas fa-right-from-bracket"></i> Se déconnecter de cet appareil</button>
        </form>
    </div>

    <script>
    {
        const API = '../modele/telechargements.php';
        const $ = id => document.getElementById(id);
        const ETATS = { RUNNING: 'En cours', PAUSE: 'En pause', IDLE: 'Au repos', STOPPED: 'Arrêté', STOPPING: 'Arrêt…' };
        let aValider = [];
        const avancements = new Map(); // dernier pourcentage affiché de chaque lien

        const octets = n => {
            if (!(n > 0)) return '0 o';
            const u = ['o', 'Ko', 'Mo', 'Go', 'To'];
            const i = Math.min(u.length - 1, Math.floor(Math.log(n) / Math.log(1024)));
            return (n / 1024 ** i).toLocaleString('fr-FR', { maximumFractionDigits: i >= 3 ? 2 : 0 }) + ' ' + u[i];
        };
        const duree = s => {
            if (!(s > 0)) return '';
            if (s < 60) return s + ' s';
            if (s < 3600) return Math.round(s / 60) + ' min';
            return Math.floor(s / 3600) + ' h ' + String(Math.round(s % 3600 / 60)).padStart(2, '0');
        };

        // Petit constructeur d'éléments : le texte passe par textContent (noms de fichiers = données externes)
        function el(tag, classe, texte) {
            const n = document.createElement(tag);
            if (classe) n.className = classe;
            if (texte !== undefined) n.textContent = texte;
            return n;
        }
        function bouton(icone, titre, onclick, classe = '') {
            const b = el('button', 'dl-mini ' + classe);
            b.type = 'button';
            b.title = titre;
            b.setAttribute('aria-label', titre);
            b.innerHTML = `<i class="fas ${icone}"></i>`;
            b.addEventListener('click', onclick);
            return b;
        }

        async function appeler(corps) {
            try {
                const r = await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(corps) });
                const d = await r.json();
                if (r.status === 401) return location.reload();
                toast(d.message || (d.success ? 'OK' : 'Erreur'), !d.success);
                return d.success;
            } catch {
                toast('Watchd ne répond pas', true);
                return false;
            } finally {
                rafraichir();
            }
        }

        function alerte(titre, texte) {
            $('alerte').hidden = !titre;
            $('alerteTitre').textContent = titre || '';
            $('alerteTexte').textContent = texte || '';
        }

        function ligneAValider(l) {
            const li = el('li', 'dl-ligne');
            const txt = el('div', 'dl-texte');
            txt.append(el('strong', '', l.nom || 'Analyse du lien…'));
            const infos = [l.taille ? octets(l.taille) : '', l.hote, l.disponibilite === 'OFFLINE' ? 'Hors ligne' : ''].filter(Boolean);
            txt.append(el('span', l.disponibilite === 'OFFLINE' ? 'dl-ko' : '', infos.join(' · ')));
            li.append(txt,
                bouton('fa-play', 'Lancer', () => appeler({ action: 'lancer', ids: [l.id] })),
                bouton('fa-xmark', 'Retirer', () => appeler({ action: 'retirerAValider', ids: [l.id] }), 'dl-mini-danger'));
            return li;
        }

        function ligneTelechargement(l) {
            const pct = l.taille > 0 ? Math.min(100, l.charge / l.taille * 100) : (l.fini ? 100 : 0);
            const li = el('li', 'dl-ligne' + (l.fini ? ' is-fini' : '') + (l.active ? '' : ' is-pause') + (l.actif ? ' is-actif' : ''));
            const txt = el('div', 'dl-texte');
            txt.append(el('strong', '', l.nom));
            const barre = el('div', 'dl-progression');
            const rempli = el('i');
            // La liste est redessinée toutes les 3 s : la barre repart de l'avancement précédent et glisse
            // jusqu'au nouveau, au lieu de sauter
            const place = p => `translateX(${(p - 100).toFixed(1)}%)`;
            rempli.style.transform = place(pct);
            const avant = avancements.get(l.id);
            if (avant !== undefined && avant !== pct && !calme) {
                rempli.animate({ transform: [place(avant), place(pct)] }, { duration: 900, easing: 'cubic-bezier(0.2, 0.8, 0.2, 1)' });
            }
            avancements.set(l.id, pct);
            barre.append(rempli);
            txt.append(barre);
            const infos = l.fini
                ? [octets(l.taille), l.statut || 'Terminé']
                : [`${octets(l.charge)} / ${l.taille ? octets(l.taille) : '?'} (${Math.floor(pct)} %)`,
                   l.actif && l.vitesse ? octets(l.vitesse) + '/s' : '',
                   l.actif ? duree(l.reste) : '',
                   !l.active ? 'En pause' : (l.statut || '')];
            txt.append(el('span', '', infos.filter(Boolean).join(' · ')));
            li.append(txt);
            if (!l.fini) {
                li.append(l.active
                    ? bouton('fa-pause', 'Mettre ce lien en pause', () => appeler({ action: 'activer', ids: [l.id], valeur: false }))
                    : bouton('fa-play', 'Reprendre ce lien', () => appeler({ action: 'activer', ids: [l.id], valeur: true })));
            }
            li.append(bouton('fa-xmark', 'Retirer de la liste (le fichier reste sur le NAS)', () => {
                if (l.fini || confirm(`Retirer « ${l.nom} » de la liste ? Le téléchargement s'arrête, le fichier partiel reste sur le NAS.`)) {
                    appeler({ action: 'retirer', ids: [l.id] });
                }
            }, 'dl-mini-danger'));
            return li;
        }

        let enCours = false;
        async function rafraichir() {
            if (enCours) return;
            enCours = true;
            try {
                const r = await fetch(API, { cache: 'no-store' });
                if (r.status === 401) return location.reload();
                const d = await r.json();
                if (!d.success) {
                    alerte(d.joignable === false ? 'JDownloader injoignable' : 'Erreur de JDownloader',
                        d.joignable === false ? ' Vérifie que le NAS est allumé, que JDownloader tourne et que son API locale est activée.' : ' ' + (d.message || ''));
                    $('etat').textContent = 'Hors ligne';
                    $('etat').dataset.etat = 'OFFLINE';
                    $('vitesse').textContent = '';
                    return;
                }
                alerte(null);
                $('etat').textContent = ETATS[d.etat] || d.etat;
                $('etat').dataset.etat = d.etat;
                $('vitesse').textContent = d.vitesse > 0 ? octets(d.vitesse) + '/s' : '';

                aValider = d.aValider;
                $('blocAValider').hidden = !aValider.length;
                $('nbAValider').textContent = aValider.length || '';
                $('aValider').replaceChildren(...aValider.map(ligneAValider));

                // Actifs d'abord, puis en attente, puis terminés
                const rang = l => l.fini ? 2 : (l.actif ? 0 : 1);
                const liste = d.telechargements.slice().sort((a, b) => rang(a) - rang(b));
                $('nbListe').textContent = liste.length || '';
                $('liste').replaceChildren(...liste.map(ligneTelechargement));
                $('vide').hidden = liste.length > 0;
                $('btnNettoyer').hidden = !liste.some(l => l.fini);
            } catch {
                alerte('Watchd ne répond pas', ' Nouvel essai dans quelques secondes.');
            } finally {
                enCours = false;
            }
        }

        document.querySelectorAll('[data-action]').forEach(b => b.addEventListener('click', () => appeler({ action: b.dataset.action })));
        $('toutLancer').addEventListener('click', () => appeler({ action: 'lancer', ids: aValider.map(l => l.id) }));

        $('formAjout').addEventListener('submit', async e => {
            e.preventDefault();
            const btn = e.submitter;
            if (btn) btn.disabled = true;
            const ok = await appeler({ action: 'ajouter', liens: $('liens').value, paquet: $('paquet').value.trim(), demarrer: $('demarrer').checked });
            if (btn) btn.disabled = false;
            if (ok) { $('liens').value = ''; $('paquet').value = ''; }
        });

        // Rafraîchit toutes les 3 s tant que la page est visible
        rafraichir();
        setInterval(() => { if (document.visibilityState === 'visible') rafraichir(); }, 3000);
        document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') rafraichir(); });
    }
    </script>
<?php endif; ?>

<?php piedDePage('../', 'telechargements'); ?>
