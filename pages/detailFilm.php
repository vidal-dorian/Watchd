<?php
// pages/detailFilm.php - Fiche d'un film ou d'une série (?type=tv) (un seul écran, sans scroll vertical)
require_once __DIR__ . '/../modele/connexionBd.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/../modele/nas.php';
require_once __DIR__ . '/../modele/fiche.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) { header('Location: ../index.php'); exit; }
$type = ($_GET['type'] ?? '') === 'tv' ? 'tv' : 'movie';
$tv = $type === 'tv';

$stmt = $pdo->prepare("SELECT *, CASE WHEN saison IS NULL THEN 'a_voir' ELSE 'en_cours' END AS statut FROM films_a_voir WHERE tmdb_id = ? AND type = ?
                       UNION ALL SELECT *, 'vu' AS statut FROM films_vus WHERE tmdb_id = ? AND type = ?");
$stmt->execute([$id, $type, $id, $type]);
$local = $stmt->fetch() ?: null;
$statut = $local['statut'] ?? 'aucun';

$stmt = $pdo->prepare("SELECT note, commentaire FROM avis WHERE tmdb_id = ? AND type = ?");
$stmt->execute([$id, $type]);
$avis = $stmt->fetch() ?: [];
$avis = ['note' => ($avis['note'] ?? null) ? (int)$avis['note'] : null, 'commentaire' => $avis['commentaire'] ?? ''];

$api = ficheTmdb($type, $id);

if (!$api && !$local) {
    http_response_code(404);
    enTete('../', 'Introuvable', null);
    echo '<div class="empty"><i class="fas fa-film"></i><strong>Introuvable</strong><a href="../index.php" class="btn btn-glass">Retour à la collection</a></div>';
    piedDePage('../', null);
    exit;
}

// Le titre local peut contenir « (Version Longue) », on le préfère
$titre = $local['titre'] ?? $api['title'] ?? $api['name'] ?? 'Titre inconnu';

// Logo : français en priorité, puis anglais, puis le premier
$logo = null;
foreach (['fr', 'en', null] as $langue) {
    foreach ($api['images']['logos'] ?? [] as $l) {
        if ($langue === null || ($l['iso_639_1'] ?? '') === $langue) { $logo = $l; break 2; }
    }
}

// Bande-annonce YouTube : française en priorité
$trailer = null;
foreach ($api['videos']['results'] ?? [] as $v) {
    if ($v['site'] !== 'YouTube' || !in_array($v['type'], ['Trailer', 'Teaser'])) continue;
    if (!$trailer || ($v['iso_639_1'] === 'fr' && $trailer['iso_639_1'] !== 'fr')) $trailer = $v;
}

$poster = imageTmdb($api['poster_path'] ?? $local['poster_path'] ?? null, 'w780');
$backdrop = imageTmdb($api['backdrop_path'] ?? $local['backdrop_path'] ?? null, 'original');
// Série : durée d'un épisode
$duree = dureeFmt($api['runtime'] ?? $api['episode_run_time'][0] ?? $api['last_episode_to_air']['runtime'] ?? $local['duree'] ?? 0);
$nbSaisons = (int)($api['number_of_seasons'] ?? $local['saisons'] ?? 0);
$saisons = saisonsFmt($nbSaisons);
// Une nouvelle saison est sortie depuis l'ajout : on met la collection à jour
if ($tv && $local && $nbSaisons !== (int)$local['saisons']) {
    foreach (['films_a_voir', 'films_vus'] as $t) {
        $pdo->prepare("UPDATE $t SET saisons = ? WHERE tmdb_id = ? AND type = 'tv'")->execute([$nbSaisons, $id]);
    }
}
$saison = $local['saison'] ?? null;
$dateSortie = $api['release_date'] ?? $api['first_air_date'] ?? $local['date_sortie'] ?? '';
$note = noteFmt($api['vote_average'] ?? $local['note_tmdb'] ?? 0);
$synopsis = ($api['overview'] ?? '') ?: ($local['synopsis'] ?? '') ?: 'Aucun résumé disponible.';
$tagline = ($api['tagline'] ?? '') ?: ($local['tagline'] ?? '');
$genres = isset($api['genres'])
    ? array_column($api['genres'], 'name')
    : array_filter(array_map('trim', explode(',', $local['genres'] ?? '')));
$cast = array_slice($api['credits']['cast'] ?? [], 0, 15);
$realisateurs = $tv
    ? array_column($api['created_by'] ?? [], 'name')
    : array_column(array_filter($api['credits']['crew'] ?? [], fn($c) => $c['job'] === 'Director'), 'name');
$titreOriginal = $api['original_title'] ?? $api['original_name'] ?? $local['titre_original'] ?? '';

$mois = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
$ts = $dateSortie ? strtotime($dateSortie) : false;
$sortieLongue = $ts ? date('j', $ts) . ' ' . $mois[date('n', $ts) - 1] . ' ' . date('Y', $ts) : '';

$images = ($poster ? "--poster: url('$poster');" : '') . ($backdrop ? "--backdrop: url('$backdrop');" : '');
// Petite affiche (celle des cartes, déjà en cache) : affichée tout de suite sous la grande, qui charge ensuite
$posterPetit = imageTmdb($api['poster_path'] ?? $local['poster_path'] ?? null);
if ($posterPetit) $images .= "--poster-petit: url('$posterPetit');";
// Pareil en paysage : petit fond (déjà chargé par la fiche d'où l'on vient) sous le grand, jamais de fond noir
$backdropPetit = imageTmdb($api['backdrop_path'] ?? $local['backdrop_path'] ?? null, 'w300');
if ($backdropPetit) $images .= "--backdrop-petit: url('$backdropPetit');";

// Visible seulement pour certains statuts (mis à jour en JS après une action)
function si($statuts, $statut) {
    return 'data-si="' . $statuts . '"' . (in_array($statut, explode(' ', $statuts)) ? '' : ' hidden');
}

function acteur($a, $avecRole) { ?>
    <div class="actor">
        <?php if ($a['profile_path']): ?>
            <img src="<?= e(imageTmdb($a['profile_path'], 'w185')) ?>" alt="" loading="lazy">
        <?php else: ?>
            <span class="avatar"><i class="fas fa-user"></i></span>
        <?php endif; ?>
        <div class="actor-name"><?= e($a['name']) ?></div>
        <?php if ($avecRole && !empty($a['character'])): ?><div class="actor-role"><?= e($a['character']) ?></div><?php endif; ?>
    </div>
<?php }

// Les grandes images sont en fond CSS (découvertes tard par le navigateur) : on les demande dès l'en-tête,
// chacune seulement sur l'écran où elle sert (voir .detail-bg dans le CSS)
$paysage = '(min-width: 768px) and (orientation: landscape)';
$precharger = [];
if ($poster) $precharger[] = [$poster, $backdrop ? "not all and $paysage" : null];
if ($backdrop) $precharger[] = [$backdrop, $poster ? $paysage : null];
if ($logo) $precharger[] = [imageTmdb($logo['file_path'], 'w500'), null];
enTete('../', $titre . ' - Watchd', null, ['barre' => false, 'classe' => 'page-detail', 'precharger' => $precharger]);
?>

    <main class="detail" id="detail" data-statut="<?= $statut ?>" style="<?= e($images) ?>">
        <div class="detail-fond" aria-hidden="true">
            <div class="detail-bg"></div>
            <div class="detail-shade"></div>
        </div>

        <a href="../index.php" class="icon-btn detail-back" aria-label="Retour"
           onclick="if (document.referrer.includes(location.host)) { history.back(); return false; }">
            <i class="fas fa-arrow-left"></i>
        </a>

        <div class="detail-content">
            <h1>
                <?php if ($logo): ?>
                    <img src="<?= e(imageTmdb($logo['file_path'], 'w500')) ?>" alt="<?= e($titre) ?>" class="detail-logo">
                <?php else: ?>
                    <span class="detail-title"><?= e($titre) ?></span>
                <?php endif; ?>
            </h1>

            <div class="detail-meta">
                <?php if ($note): ?><span class="pill pill-note"><i class="fas fa-star"></i> <?= $note ?></span><?php endif; ?>
                <?php if ($ts): ?><span><?= date('Y', $ts) ?></span><?php endif; ?>
                <?php if ($tv): ?>
                    <span class="pill pill-serie"><i class="fas fa-tv"></i> Série</span>
                    <?php if ($saisons): ?><span><?= $saisons ?></span><?php endif; ?>
                <?php elseif ($duree): ?><span><?= $duree ?></span><?php endif; ?>
                <?php if (isExtended($titre)): ?><span class="pill pill-vl">Version longue</span><?php endif; ?>
                <span class="pill pill-avoir" <?= si('a_voir', $statut) ?>><i class="fas fa-bookmark"></i> Dans ma liste</span>
                <span class="pill pill-encours" <?= si('en_cours', $statut) ?>><i class="fas fa-play"></i> En cours</span>
                <span class="pill pill-vu" <?= si('vu', $statut) ?>><i class="fas fa-check"></i> Vu</span>
                <button type="button" class="pill pill-perso" id="ouvrirAvis" <?= si('vu', $statut) ?> title="Mon avis">
                    <i class="fas fa-heart"></i> <span id="maNote"><?= $avis['note'] ? $avis['note'] . '/10' : 'Noter' ?></span>
                </button>
                <?php if (!$tv && estSurNas($id)): ?><span class="pill pill-nas" title="Le fichier est déjà sur le NAS"><i class="fas fa-hard-drive"></i> Sur le NAS</span><?php endif; ?>
                <?php if (!$tv): ?>
                    <button type="button" class="pill pill-radarr" id="radarrPill" hidden title="Voir le détail Radarr">
                        <i class="fas fa-server" id="radarrPillIcon"></i> <span id="radarrPillText"></span>
                    </button>
                <?php endif; ?>
            </div>

            <?php if ($genres): ?><p class="detail-genres"><?= e(implode(' · ', $genres)) ?></p><?php endif; ?>

            <p class="detail-synopsis" id="synopsis"><?= e($synopsis) ?></p>
            <button type="button" class="lien-plus" id="plusInfos">Plus d'infos <i class="fas fa-chevron-right"></i></button>

            <div class="actions">
                <button type="button" class="btn btn-primary" data-action="addMovie" <?= si('aucun', $statut) ?>>
                    <i class="fas fa-plus"></i> Ajouter à ma liste
                </button>
                <?php if ($tv && $nbSaisons): ?>
                    <button type="button" class="btn btn-primary" id="ouvrirSaisons" <?= si('a_voir en_cours', $statut) ?>>
                        <i class="fas fa-play"></i> <span id="saisonLabel"><?= $saison ? "Saison $saison / $nbSaisons" : 'Commencer' ?></span>
                    </button>
                    <button type="button" class="btn btn-glass btn-round has-label" data-action="marquerVu" <?= si('a_voir en_cours', $statut) ?>
                            aria-label="Marquer comme vue" title="Marquer comme vue">
                        <i class="fas fa-check"></i><span class="btn-label">Marquer comme vue</span>
                    </button>
                <?php else: ?>
                    <button type="button" class="btn btn-primary" data-action="marquerVu" <?= si('a_voir en_cours', $statut) ?>>
                        <i class="fas fa-check"></i> Marquer comme vu
                    </button>
                <?php endif; ?>
                <button type="button" class="btn btn-glass" data-action="demarquerVu" <?= si('vu', $statut) ?>>
                    <i class="fas fa-rotate-left"></i> Remettre à voir
                </button>
                <?php if ($trailer): ?>
                    <button type="button" class="btn btn-glass btn-round has-label" id="voirTrailer" aria-label="Bande-annonce" title="Bande-annonce">
                        <i class="fas fa-play"></i><span class="btn-label">Bande-annonce</span>
                    </button>
                <?php endif; ?>
                <?php if (!$tv): ?>
                    <button type="button" class="btn btn-glass btn-round has-label" id="btnRadarr" aria-label="Télécharger via Radarr" title="Télécharger via Radarr">
                        <i class="fas fa-download" id="radarrIcon"></i><span class="btn-label" id="radarrLabel">Radarr</span>
                    </button>
                <?php endif; ?>
                <button type="button" class="btn btn-glass btn-round btn-danger" data-action="supprimerFilm" <?= si('a_voir en_cours vu', $statut) ?>
                        data-confirm="Retirer <?= $tv ? 'cette série' : 'ce film' ?> de ta collection ?" aria-label="Retirer de la collection" title="Retirer de la collection">
                    <i class="fas fa-trash"></i>
                </button>
            </div>

            <?php if ($cast): ?>
                <div class="cast" aria-label="Distribution">
                    <?php foreach ($cast as $a) acteur($a, false); ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="fiche-voile" aria-hidden="true"></div>
        <button type="button" class="fiche-fleche fiche-prec" aria-label="Film précédent" hidden><i class="fas fa-chevron-left"></i></button>
        <button type="button" class="fiche-fleche fiche-suiv" aria-label="Film suivant" hidden><i class="fas fa-chevron-right"></i></button>
    </main>
    <div class="fiche-voisine" id="ficheVoisine" aria-hidden="true"><div class="fv-img"></div><div class="fv-ombre"></div></div>
    <div class="fiche-voisine fv-prec" id="ficheVoisinePrec" aria-hidden="true"><div class="fv-img"></div><div class="fv-ombre"></div></div>

    <dialog class="sheet" id="infosDialog" aria-labelledby="infosTitre">
        <div class="sheet-grab"></div>
        <div class="sheet-head">
            <h2 id="infosTitre"><?= e($titre) ?></h2>
            <button type="button" class="icon-btn" aria-label="Fermer" onclick="infosDialog.close()"><i class="fas fa-xmark"></i></button>
        </div>
        <div class="sheet-body">
            <?php if ($tagline): ?><p class="infos-tagline">« <?= e($tagline) ?> »</p><?php endif; ?>
            <p class="infos-synopsis"><?= e($synopsis) ?></p>
            <dl class="facts">
                <?php if ($realisateurs): ?><dt><?= $tv ? 'Création' : 'Réalisation' ?></dt><dd><?= e(implode(', ', $realisateurs)) ?></dd><?php endif; ?>
                <?php if ($titreOriginal && $titreOriginal !== $titre): ?><dt>Titre original</dt><dd><?= e($titreOriginal) ?></dd><?php endif; ?>
                <?php if ($sortieLongue): ?><dt><?= $tv ? 'Première diffusion' : 'Sortie' ?></dt><dd><?= $sortieLongue ?></dd><?php endif; ?>
                <?php if ($saisons): ?><dt>Saisons</dt><dd><?= $saisons ?></dd><?php endif; ?>
                <?php if ($duree): ?><dt><?= $tv ? "Durée d'un épisode" : 'Durée' ?></dt><dd><?= $duree ?></dd><?php endif; ?>
                <?php if ($genres): ?><dt>Genres</dt><dd><?= e(implode(', ', $genres)) ?></dd><?php endif; ?>
                <?php if ($note): ?><dt>Note TMDB</dt><dd><?= $note ?> / 10</dd><?php endif; ?>
            </dl>
            <?php if ($cast): ?>
                <p class="sheet-label">Distribution</p>
                <div class="cast-grid">
                    <?php foreach ($cast as $a) acteur($a, true); ?>
                </div>
            <?php endif; ?>
        </div>
    </dialog>

    <dialog class="sheet" id="avisDialog" aria-labelledby="avisTitre">
        <div class="sheet-grab"></div>
        <div class="sheet-head">
            <h2 id="avisTitre">Mon avis</h2>
            <button type="button" class="icon-btn" aria-label="Fermer" onclick="avisDialog.close()"><i class="fas fa-xmark"></i></button>
        </div>
        <div class="sheet-body">
            <p class="sheet-label">Ma note sur 10</p>
            <div class="chips chips-note" id="notes">
                <?php for ($n = 1; $n <= 10; $n++): ?>
                    <button type="button" class="chip" data-note="<?= $n ?>" aria-label="<?= $n ?> sur 10"><?= $n ?></button>
                <?php endfor; ?>
            </div>
            <label class="sheet-label" for="commentaire">Commentaire</label>
            <textarea class="champ" id="commentaire" rows="5" maxlength="2000" placeholder="Ce que tu en as pensé…"></textarea>
        </div>
        <div class="sheet-foot">
            <button type="button" class="btn btn-glass" onclick="avisDialog.close()">Annuler</button>
            <button type="button" class="btn btn-primary" id="enregistrerAvis">Enregistrer</button>
        </div>
    </dialog>

<?php if ($tv && $nbSaisons): ?>
    <dialog class="sheet" id="saisonsDialog" aria-labelledby="saisonsTitre">
        <div class="sheet-grab"></div>
        <div class="sheet-head">
            <h2 id="saisonsTitre">Où j'en suis</h2>
            <button type="button" class="icon-btn" aria-label="Fermer" onclick="saisonsDialog.close()"><i class="fas fa-xmark"></i></button>
        </div>
        <div class="sheet-body">
            <p class="sheet-label">Je regarde la saison…</p>
            <div class="chips chips-note" id="saisons">
                <?php for ($n = 1; $n <= $nbSaisons; $n++): ?>
                    <button type="button" class="chip" data-saison="<?= $n ?>" aria-label="Saison <?= $n ?>"><?= $n ?></button>
                <?php endfor; ?>
            </div>
        </div>
    </dialog>
<?php endif; ?>

<?php if ($trailer): ?>
    <dialog class="sheet sheet-video" id="videoDialog" aria-label="Bande-annonce">
        <div class="video"><iframe id="videoFrame" title="Bande-annonce" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen></iframe></div>
    </dialog>
<?php endif; ?>

    <script>
        const TMDB_ID = <?= $id ?>, TYPE = '<?= $type ?>';
        const detail = document.getElementById('detail');
        const infosDialog = document.getElementById('infosDialog');
        const SUIVANT = { addMovie: 'a_voir', marquerVu: 'vu', demarquerVu: 'a_voir', supprimerFilm: 'aucun' };
        const MESSAGES = { addMovie: 'Ajouté à ta liste', marquerVu: TYPE === 'tv' ? 'Marquée comme vue' : 'Marqué comme vu', demarquerVu: 'Remis dans « à voir »', supprimerFilm: 'Retiré de ta collection' };

        const avisDialog = document.getElementById('avisDialog');
        const notes = [...document.querySelectorAll('#notes .chip')];
        const commentaire = document.getElementById('commentaire');
        let avis = <?= json_encode($avis, JSON_HEX_TAG) ?>;
        let noteChoisie = null;

        async function poster(action, donnees = {}) {
            const r = await fetch('../modele/' + action + '.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ tmdb_id: TMDB_ID, type: TYPE, ...donnees }),
            });
            const d = await r.json();
            if (!d.success) throw new Error(d.message);
        }

        function choisirNote(n) {
            noteChoisie = n;
            notes.forEach(c => c.setAttribute('aria-pressed', +c.dataset.note === n));
        }
        function ouvrirAvis() {
            choisirNote(avis.note);
            commentaire.value = avis.commentaire || '';
            avisDialog.showModal();
        }
        function majAvis(nouvel) {
            avis = nouvel;
            document.getElementById('maNote').textContent = avis.note ? avis.note + '/10' : 'Noter';
        }
        document.getElementById('ouvrirAvis').addEventListener('click', ouvrirAvis);
        // Re-cliquer sur la note choisie la retire
        notes.forEach(c => c.addEventListener('click', () => choisirNote(+c.dataset.note === noteChoisie ? null : +c.dataset.note)));
        document.getElementById('enregistrerAvis').addEventListener('click', async e => {
            const btn = e.currentTarget;
            const nouvel = { note: noteChoisie, commentaire: commentaire.value.trim() };
            btn.disabled = true;
            try {
                await poster('noterFilm', nouvel);
                majAvis(nouvel);
                avisDialog.close();
                toast(nouvel.note || nouvel.commentaire ? 'Avis enregistré' : 'Avis effacé');
            } catch (e) {
                toast('Erreur : ' + e.message, true);
            }
            btn.disabled = false;
        });

        // Séries : saison en cours (les saisons d'avant sont vues)
        const saisonsDialog = document.getElementById('saisonsDialog');
        const chipsSaison = [...document.querySelectorAll('#saisons .chip')];
        const labelSaison = document.getElementById('saisonLabel');
        let saison = <?= json_encode($saison ? (int)$saison : null) ?>;
        function majSaison(s) {
            saison = s;
            if (labelSaison) labelSaison.textContent = s ? `Saison ${s} / ${chipsSaison.length}` : 'Commencer';
            chipsSaison.forEach(c => {
                c.setAttribute('aria-pressed', +c.dataset.saison === s);
                c.classList.toggle('is-done', +c.dataset.saison < s);
            });
        }
        majSaison(saison);
        document.getElementById('ouvrirSaisons')?.addEventListener('click', () => saisonsDialog.showModal());
        // Re-cliquer sur la saison en cours la retire : la série redevient « à voir »
        chipsSaison.forEach(c => c.addEventListener('click', async () => {
            const s = +c.dataset.saison === saison ? null : +c.dataset.saison;
            try {
                await poster('saison', { saison: s });
                majSaison(s);
                afficherStatut(s ? 'en_cours' : 'a_voir');
                saisonsDialog.close();
                toast(s ? `Saison ${s} en cours` : 'Remise dans « à voir »');
                noterModif();
            } catch (e) {
                toast('Erreur : ' + e.message, true);
            }
        }));

        function afficherStatut(statut) {
            detail.dataset.statut = statut;
            document.querySelectorAll('[data-si]').forEach(el => el.hidden = !el.dataset.si.split(' ').includes(statut));
        }

        document.querySelectorAll('[data-action]').forEach(btn => btn.addEventListener('click', async () => {
            const action = btn.dataset.action;
            if (btn.dataset.confirm && !confirm(btn.dataset.confirm)) return;
            btn.disabled = true;
            try {
                await poster(action);
                if (action === 'supprimerFilm') majAvis({ note: null, commentaire: '' });
                majSaison(null); // vu, remis à voir ou retiré : la série n'est plus « en cours »
                if (action === 'marquerVu') eclat(btn, ['#30d158', '#7ceaa3', '#f5c518', '#fff']);
                if (action === 'addMovie') eclat(btn, ['#ff4d5a', '#fff']);
                const maj = () => afficherStatut(SUIVANT[action]);
                // La transition peut être annulée (onglet caché...) : la mise à jour se fait quand même.
                // .vt-statut : seul le texte change en fondu, l'affiche et l'ambiance ne bougent pas
                if (document.startViewTransition) {
                    document.documentElement.classList.add('vt-statut');
                    const t = document.startViewTransition(maj);
                    t.ready.catch(() => {});
                    t.finished.finally(() => document.documentElement.classList.remove('vt-statut'));
                } else maj();
                toast(MESSAGES[action]);
                noterModif();
                if (action === 'marquerVu' && !avis.note) ouvrirAvis();
            } catch (e) {
                toast('Erreur : ' + e.message, true);
            }
            btn.disabled = false;
        }));

        // calme : réglage « Réduire les animations », voir layout.php

        // Profondeur : seule l'image de fond bouge, le texte reste fixe.
        // PC : suit la souris. Téléphone : on fait glisser le doigt sur l'image pour « regarder autour ».
        const couches = [[detail.querySelector('.detail-bg'), 10, 14]];
        // decalFond : retard de l'image sur sa carte quand on glisse vers la fiche voisine (en % de sa largeur)
        let cx = 0, cy = 0, vx = 0, vy = 0, boucle = 0, glisseFiche = false, decalFond = 0;
        function poserFond() {
            couches.forEach(([el, ax, ay]) => el && (el.style.translate = `calc(${decalFond.toFixed(3)}% + ${(cx * ax).toFixed(2)}px) ${(cy * ay).toFixed(2)}px`));
        }
        function anime() {
            cx += (vx - cx) * 0.08; cy += (vy - cy) * 0.08;
            poserFond();
            boucle = Math.abs(vx - cx) + Math.abs(vy - cy) > 0.002 ? requestAnimationFrame(anime) : 0;
        }
        function viser(x, y) {
            vx = Math.max(-1, Math.min(1, x)); vy = Math.max(-1, Math.min(1, y));
            if (!boucle) boucle = requestAnimationFrame(anime);
        }
        if (!calme) {
            if (matchMedia('(hover: hover) and (pointer: fine)').matches) {
                addEventListener('pointermove', e => viser(1 - e.clientX / innerWidth * 2, 1 - e.clientY / innerHeight * 2), { passive: true });
                document.documentElement.addEventListener('pointerleave', () => viser(0, 0));
            } else {
                let x0 = 0, y0 = 0, actif = false;
                detail.addEventListener('touchstart', e => {
                    actif = e.touches.length === 1 && !e.target.closest('a, button, .cast, .detail-synopsis');
                    if (actif) { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; }
                }, { passive: true });
                detail.addEventListener('touchmove', e => {
                    if (actif && !glisseFiche) viser((e.touches[0].clientX - x0) / 130, (e.touches[0].clientY - y0) / 170);
                }, { passive: true });
                const lacher = () => { if (actif) { actif = false; viser(0, 0); } };
                detail.addEventListener('touchend', lacher);
                detail.addEventListener('touchcancel', lacher);
            }
        }

        // ---------- Films voisins : glisser vers la fiche d'à côté, comme dans le carrousel ----------
        // La liste vient de la page d'où l'on a ouvert la fiche (même rangée, grille filtrée ou carrousel).
        {
            let voisins = [];
            try { voisins = JSON.parse(sessionStorage.getItem('vt-voisins')) || []; } catch {}
            const cle = u => { const x = new URL(u, location.href); return (x.searchParams.get('type') === 'tv' ? 'tv' : 'movie') + ':' + (+x.searchParams.get('id')); };
            const ici = voisins.findIndex(v => cle(v.h) === cle(location.href));
            const voisinDe = sens => ici < 0 ? null : voisins[ici + sens] ?? null;
            const paysage = matchMedia('(min-width: 768px) and (orientation: landscape)');
            const imageDe = v => paysage.matches ? (v.f || v.p) : (v.p || v.f);
            // Version minuscule de l'image (TMDB : /original/ -> /w300/ ; l'affiche w780 -> w342) : elle charge
            // tout de suite et sert de fond le temps que la grande arrive, pour ne jamais montrer un fond noir
            const petiteDe = u => u.replace('/t/p/original/', '/t/p/w300/').replace('/t/p/w780/', '/t/p/w342/');
            const fondDe = v => { const u = imageDe(v); const p = petiteDe(u); return p === u ? `url("${u}")` : `url("${u}"), url("${p}")`; };
            const couche = document.getElementById('ficheVoisine');
            const couches = { '1': couche, '-1': document.getElementById('ficheVoisinePrec') };
            const imagesVoisines = { '1': couches[1].querySelector('.fv-img'), '-1': couches[-1].querySelector('.fv-img') };
            const voile = detail.querySelector('.fiche-voile');
            const fleches = { '-1': detail.querySelector('.fiche-prec'), '1': detail.querySelector('.fiche-suiv') };
            // PC : la fiche est une carte, les fiches voisines attendent à côté (comme le carrousel).
            // Téléphone : plein écran, la voisine recouvre la fiche (pas de place à perdre sur les côtés).
            const modeCartes = paysage;

            if (ici >= 0) {
                [-1, 1].forEach(sens => {
                    const v = voisinDe(sens);
                    if (!v) return;
                    fleches[sens].hidden = false;
                    fleches[sens].addEventListener('click', () => partir(sens, 0, 700));
                    // Images et fiche du voisin prêtes avant le geste
                    new Image().src = petiteDe(imageDe(v));
                    (window.requestIdleCallback ?? setTimeout)(() => {
                        new Image().src = imageDe(v);
                        if (typeof prechargerFiches === 'function') prechargerFiches([{ href: v.h }]);
                    });
                });
            }

            let k = 0, sensCourant = 0, anim = 0, parti = false;
            // Mode cartes : les deux voisines sont posées dès l'ouverture, de part et d'autre
            function installerCartes() {
                [-1, 1].forEach(sens => {
                    const v = voisinDe(sens), c = couches[sens];
                    c.style.zIndex = c.style.translate = '';
                    c.style.removeProperty('--sombre');
                    c.classList.toggle('is-visible', modeCartes.matches && !!v);
                    if (v && modeCartes.matches) c.querySelector('.fv-img').style.backgroundImage = fondDe(v);
                });
                detail.style.zIndex = detail.style.position = detail.style.translate = '';
                voile.style.setProperty('--sombre', 0);
                sensCourant = 0; k = 0;
                decalFond = 0;
                [-1, 1].forEach(sens => { imagesVoisines[sens].style.translate = ''; });
                if (modeCartes.matches) poser(); else poserFond();
            }
            installerCartes();
            modeCartes.addEventListener('change', installerCartes);
            function preparer(sens) {
                if (modeCartes.matches || sens === sensCourant) return;
                sensCourant = sens;
                const v = voisinDe(sens);
                couche.classList.toggle('is-visible', !!v);
                if (!v) return;
                couche.querySelector('.fv-img').style.backgroundImage = fondDe(v);
                // Vers la droite (suivant) la voisine passe par-dessus ; vers la gauche, la fiche part par-dessus elle
                couche.style.zIndex = sens > 0 ? 3 : 1;
                detail.style.zIndex = sens > 0 ? 1 : 2;
                detail.style.position = 'relative';
            }
            // k : 0 = fiche actuelle, 1 = voisine à la place de la fiche ; sens : 1 suivant, -1 précédent
            function poser() {
                if (modeCartes.matches) {
                    // Toutes les cartes glissent ensemble, côte à côte, séparées par le même écart ;
                    // l'image de chaque carte glisse un peu moins vite que son cadre
                    // (tout en translate : déplacer l'image par left/right la redessinait en entier à chaque pas)
                    const placer = (el, d) => {
                        el.style.translate = `calc(${d.toFixed(4)} * (100% + var(--carte-ecart))) 0`;
                        return -Math.max(-1, Math.min(1, d)) * 14;
                    };
                    decalFond = placer(detail, -k);
                    poserFond();
                    imagesVoisines[1].style.translate = `${placer(couches[1], 1 - k).toFixed(3)}% 0`;
                    imagesVoisines[-1].style.translate = `${placer(couches[-1], -1 - k).toFixed(3)}% 0`;
                    return;
                }
                const a = Math.abs(k), sens = Math.sign(k) || sensCourant;
                if (sens > 0) {
                    couche.style.translate = `${((1 - a) * 100).toFixed(3)}% 0`;
                    couche.style.setProperty('--sombre', 0);
                    detail.style.translate = `${(-a * 30).toFixed(3)}% 0`;
                    voile.style.setProperty('--sombre', (a * 0.75).toFixed(3));
                } else {
                    detail.style.translate = `${(a * 100).toFixed(3)}% 0`;
                    voile.style.setProperty('--sombre', 0);
                    couche.style.translate = `${(-(1 - a) * 30).toFixed(3)}% 0`;
                    couche.style.setProperty('--sombre', ((1 - a) * 0.75).toFixed(3));
                }
            }
            function versK(cible, duree, fin) {
                cancelAnimationFrame(anim);
                const depart = k, t0 = performance.now();
                const pas = t => {
                    const p = calme ? 1 : Math.min(1, (t - t0) / duree);
                    k = depart + (cible - depart) * (1 - Math.pow(1 - p, 3));
                    poser();
                    if (p < 1) anim = requestAnimationFrame(pas); else fin?.();
                };
                anim = requestAnimationFrame(pas);
            }
            function partir(sens, depuis = 0, duree = 450) {
                const v = voisinDe(sens);
                if (!v || parti) return;
                parti = true;
                if (!depuis) { preparer(sens); detail.classList.add('glisse'); }
                versK(sens, duree, () => {
                    try {
                        sessionStorage.setItem('vt-glisse', Date.now());
                        sessionStorage.setItem('vt-lien', v.r);
                    } catch {}
                    racine.classList.add('vt-glisse');
                    location.replace(v.h);
                });
            }
            function revenir() {
                versK(0, 260, () => {
                    detail.classList.remove('glisse');
                    if (modeCartes.matches) return;
                    detail.style.translate = couche.style.translate = '';
                    couche.classList.remove('is-visible');
                    sensCourant = 0;
                });
            }
            // Retour arrière sur cette page après être partie : on remet tout en place
            addEventListener('pageshow', e => {
                if (!e.persisted || !parti) return;
                parti = false; k = 0; poser(); revenir();
                racine.classList.remove('vt-glisse');
            });

            // Clavier (PC)
            addEventListener('keydown', e => {
                if (ici < 0 || document.querySelector('dialog[open]') || e.target.closest?.('input, textarea')) return;
                if (e.key === 'ArrowRight') partir(1, 0, 700);
                if (e.key === 'ArrowLeft') partir(-1, 0, 700);
            });

            // Doigt (ou souris) : la voisine suit le geste ; un tiers d'écran ou un geste vif suffit
            let geste = null, finGeste = 0;
            detail.addEventListener('click', e => {
                if (performance.now() - finGeste < 350) { e.preventDefault(); e.stopPropagation(); }
            }, { capture: true });
            detail.addEventListener('pointerdown', e => {
                if (ici < 0 || parti || e.button !== 0 || e.target.closest('.cast, dialog, input, textarea')) return;
                geste = { x: e.clientX, y: e.clientY, id: e.pointerId, actif: false, vx: 0, t: performance.now(), dx: e.clientX };
            });
            detail.addEventListener('pointermove', e => {
                if (!geste || e.pointerId !== geste.id) return;
                const dx = e.clientX - geste.x, dy = e.clientY - geste.y;
                if (!geste.actif) {
                    if (Math.abs(dy) > 10 && Math.abs(dy) > Math.abs(dx)) { geste = null; return; }
                    if (Math.abs(dx) < 10) return;
                    geste.actif = true;
                    geste.x = e.clientX;
                    glisseFiche = true;
                    viser(0, 0);
                    cancelAnimationFrame(anim);
                    detail.classList.add('glisse');
                    detail.setPointerCapture(e.pointerId);
                }
                const brut = -(e.clientX - geste.x) / innerWidth;
                const sens = Math.sign(brut) || 1;
                preparer(sens);
                // Pas de voisin de ce côté : la fiche résiste un peu
                k = voisinDe(sens) ? Math.max(-1, Math.min(1, brut)) : sens * Math.min(0.08, Math.abs(brut) * 0.25);
                poser();
                const t = performance.now();
                geste.vx = (e.clientX - geste.dx) / Math.max(1, t - geste.t);
                geste.dx = e.clientX; geste.t = t;
            });
            const lacher = () => {
                if (!geste) return;
                const g = geste; geste = null; glisseFiche = false;
                if (!g.actif) return;
                finGeste = performance.now();
                const sens = Math.sign(k);
                const vite = Math.abs(g.vx) > 0.35 && Math.sign(-g.vx) === sens;
                if (sens && voisinDe(sens) && (vite || Math.abs(k) > 0.3)) partir(sens, k, 200 + 250 * (1 - Math.abs(k)));
                else revenir();
            };
            detail.addEventListener('pointerup', lacher);
            detail.addEventListener('pointercancel', lacher);
        }

        // Petite gerbe d'étincelles autour d'un bouton (film vu, ajouté à la liste)
        function eclat(el, couleurs) {
            if (calme) return;
            const r = el.getBoundingClientRect(), x = r.left + r.width / 2, y = r.top + r.height / 2;
            // Calque unique et nommé : les étincelles restent visibles par-dessus la transition de statut
            let calque = document.getElementById('eclats');
            if (!calque) {
                calque = document.createElement('div');
                calque.id = 'eclats';
                calque.className = 'eclats';
                document.body.append(calque);
            }
            for (let i = 0; i < 18; i++) {
                const p = document.createElement('i');
                p.className = 'eclat';
                p.style.cssText = `left:${x}px;top:${y}px;background:${couleurs[i % couleurs.length]}`;
                calque.append(p);
                const a = i / 18 * Math.PI * 2 + Math.random() * 0.35, d = 55 + Math.random() * 70;
                p.animate([
                    { transform: 'translate(-50%, -50%) scale(1)', opacity: 1 },
                    { transform: `translate(calc(-50% + ${Math.cos(a) * d}px), calc(-50% + ${Math.sin(a) * d}px)) scale(0)`, opacity: 0 },
                ], { duration: 650 + Math.random() * 300, easing: 'cubic-bezier(0.2, 0.7, 0.3, 1)' }).finished.then(() => p.remove());
            }
        }

        // Synopsis : fondu en bas quand il est coupé faute de place
        const synopsis = document.getElementById('synopsis');
        new ResizeObserver(() => synopsis.classList.toggle('is-clamped', synopsis.scrollHeight > synopsis.clientHeight + 1)).observe(synopsis);
        synopsis.addEventListener('click', () => infosDialog.showModal());
        document.getElementById('plusInfos').addEventListener('click', () => infosDialog.showModal());

        document.querySelectorAll('dialog').forEach(d => d.addEventListener('click', e => { if (e.target === d) d.close(); }));

        <?php if ($trailer): ?>
        const videoDialog = document.getElementById('videoDialog');
        const videoFrame = document.getElementById('videoFrame');
        document.getElementById('voirTrailer').addEventListener('click', () => {
            videoFrame.src = 'https://www.youtube-nocookie.com/embed/' + <?= json_encode($trailer['key'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> + '?autoplay=1&rel=0';
            videoDialog.showModal();
        });
        videoDialog.addEventListener('close', () => videoFrame.src = 'about:blank');
        <?php endif; ?>

        <?php if (!$tv): ?>
        const btnRadarr = document.getElementById('btnRadarr');
        const radarrIcon = document.getElementById('radarrIcon');
        const radarrLabel = document.getElementById('radarrLabel');
        const radarrPill = document.getElementById('radarrPill');
        const radarrPillIcon = document.getElementById('radarrPillIcon');
        const radarrPillText = document.getElementById('radarrPillText');
        let radarrDetail = '';
        let radarrTimer = null;

        function appliquerEtatRadarr(d) {
            const state = d.state || 'not_added';
            btnRadarr.dataset.state = state;
            radarrIcon.className = 'fas ' + (d.icon || 'fa-download');
            radarrLabel.textContent = d.label || 'Radarr';
            radarrDetail = d.detail || '';
            btnRadarr.title = radarrDetail;

            if (d.pill) {
                radarrPill.hidden = false;
                radarrPill.dataset.state = state;
                radarrPillIcon.className = 'fas ' + (d.icon || 'fa-server');
                radarrPillText.textContent = d.pill;
            } else {
                radarrPill.hidden = true;
            }

            clearTimeout(radarrTimer);
            if (d.active) {
                radarrTimer = setTimeout(verifierStatutRadarr, 5000);
            }
        }

        async function verifierStatutRadarr() {
            if (document.hidden) {
                radarrTimer = setTimeout(verifierStatutRadarr, 5000);
                return;
            }
            try {
                const r = await fetch('../modele/radarr.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ tmdb_id: TMDB_ID, action: 'status' })
                });
                const d = await r.json();
                if (d.success) appliquerEtatRadarr(d);
            } catch {}
        }

        verifierStatutRadarr();

        radarrPill.addEventListener('click', () => {
            if (radarrDetail) toast(radarrDetail);
        });

        btnRadarr.addEventListener('click', async () => {
            btnRadarr.disabled = true;
            const prevClass = radarrIcon.className;
            radarrIcon.className = 'fas fa-spinner fa-spin';
            try {
                const r = await fetch('../modele/radarr.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ tmdb_id: TMDB_ID, action: 'add' })
                });
                const d = await r.json();
                if (!d.success) throw new Error(d.message);
                toast(d.message);
                appliquerEtatRadarr(d);
            } catch (e) {
                radarrIcon.className = prevClass;
                toast('Radarr : ' + e.message, true);
            }
            btnRadarr.disabled = false;
        });
        <?php endif; ?>
    </script>

<?php piedDePage('../', null, false); ?>