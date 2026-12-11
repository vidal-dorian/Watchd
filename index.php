<?php
// index.php - Collection
require_once __DIR__ . '/modele/connexionBd.php';
require_once __DIR__ . '/pages/layout.php';
require_once __DIR__ . '/modele/nas.php';
require_once __DIR__ . '/modele/fiche.php';

$sql = "SELECT T.*, s.nom AS saga_nom, s.poster_path AS saga_poster, s.backdrop_path AS saga_backdrop
        FROM (
            SELECT *, CASE WHEN saison IS NULL THEN 'a_voir' ELSE 'en_cours' END AS statut FROM films_a_voir
            UNION ALL
            SELECT *, 'vu' AS statut FROM films_vus
        ) AS T
        LEFT JOIN sagas s ON T.saga_id = s.id
        ORDER BY T.date_ajout DESC";
$allFilms = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

// Groupement : un film seul ou une saga (à la position de son film le plus récent)
$affichage = [];
$sagas = [];
$genres = [];
$nbVus = $nbEnCours = $nbSeries = 0;

foreach ($allFilms as $f) {
    if ($f['statut'] === 'vu') $nbVus++;
    if ($f['statut'] === 'en_cours') $nbEnCours++;
    if ($f['type'] === 'tv') $nbSeries++;
    foreach (array_filter(array_map('trim', explode(',', $f['genres'] ?? ''))) as $g) $genres[$g] = true;

    if (!empty($f['saga_id'])) {
        $sId = $f['saga_id'];
        if (!isset($sagas[$sId])) {
            $sagas[$sId] = [
                'id' => $sId,
                'nom' => $f['saga_nom'],
                'poster_path' => $f['saga_poster'] ?: $f['poster_path'],
                'backdrop_path' => $f['saga_backdrop'] ?: $f['backdrop_path'],
                'films' => [],
            ];
            $affichage[] = ['saga' => $sId];
        }
        $sagas[$sId]['films'][] = $f;
    } else {
        $affichage[] = ['film' => $f];
    }
}

// Une saga avec un seul film dans la collection s'affiche comme un film normal
foreach ($affichage as &$item) {
    if (isset($item['saga']) && count($sagas[$item['saga']]['films']) === 1) {
        $film = $sagas[$item['saga']]['films'][0];
        unset($sagas[$item['saga']]);
        $item = ['film' => $film];
    }
}
unset($item);

$genres = array_keys($genres);
sort($genres);
$nbAVoir = count($allFilms) - $nbVus - $nbEnCours;

// Hero (PC) : jusqu'à 5 films, en priorité ceux qui restent à voir
$avecImage = array_filter($allFilms, fn($f) => $f['backdrop_path'] && $f['synopsis']);
$aVoirAvecImage = array_filter($avecImage, fn($f) => $f['statut'] !== 'vu');
$heros = count($aVoirAvecImage) >= 3 ? $aVoirAvecImage : $avecImage;
shuffle($heros);
$heros = array_slice($heros, 0, 6);

// Logo du titre (comme sur la fiche) s'il est déjà en cache : jamais d'appel à TMDB ici,
// la fiche préchargée le fournira à la prochaine ouverture
function logoEnCache($type, $id) {
    $fichier = cheminCacheFiche($type === 'tv' ? 'tv' : 'movie', $id);
    if (!is_file($fichier)) return null;
    $api = json_decode((string)@file_get_contents($fichier), true);
    foreach (['fr', 'en', null] as $langue) {
        foreach ($api['images']['logos'] ?? [] as $l) {
            if ($langue === null || ($l['iso_639_1'] ?? '') === $langue) return $l['file_path'];
        }
    }
    return null;
}

// Rangées façon app TV : quelques sélections qui défilent à l'horizontale au-dessus de la collection
$rangees = [];
$enCours = array_values(array_filter($allFilms, fn($f) => $f['statut'] === 'en_cours'));
if ($enCours) $rangees[] = ['id' => 'reprendre', 'titre' => 'Reprendre', 'filtre' => 'encours', 'films' => $enCours];
$aVoir = array_values(array_filter($allFilms, fn($f) => $f['statut'] === 'a_voir'));
if (count($aVoir) >= 3) $rangees[] = ['id' => 'recents', 'titre' => 'Ajoutés récemment', 'filtre' => 'avoir', 'films' => array_slice($aVoir, 0, 20)];
$mieuxNotes = array_filter($aVoir, fn($f) => (float)$f['note_tmdb'] >= 7);
usort($mieuxNotes, fn($a, $b) => (float)$b['note_tmdb'] <=> (float)$a['note_tmdb']);
if (count($mieuxNotes) >= 4) $rangees[] = ['id' => 'notes', 'titre' => 'Les mieux notés à voir', 'filtre' => 'avoir', 'films' => array_slice($mieuxNotes, 0, 20)];
// Genre le plus présent dans ce qui reste à voir
$parGenre = [];
foreach ($aVoir as $f) foreach (array_filter(array_map('trim', explode(',', $f['genres'] ?? ''))) as $g) $parGenre[$g][] = $f;
uasort($parGenre, fn($a, $b) => count($b) <=> count($a));
foreach (array_slice($parGenre, 0, 1, true) as $g => $films) {
    if (count($films) >= 4) $rangees[] = ['id' => 'genre', 'titre' => $g, 'genre' => mb_strtolower($g), 'films' => array_slice($films, 0, 20)];
}

// Attributs utilisés par le filtre JS
function attrsFiltre($titres, $genres, $duree, $aVoir, $vus, $type = 'movie', $enCours = false) {
    return sprintf('data-titre="%s" data-genres="%s" data-duree="%d" data-avoir="%d" data-vus="%d" data-encours="%d" data-type="%s"',
        e(mb_strtolower(implode(' | ', $titres))), e(mb_strtolower($genres)), $duree, $aVoir, $vus, $enCours, $type);
}

// Film : durée ; série : nombre de saisons
function longueur($f) {
    return $f['type'] === 'tv' ? saisonsFmt($f['saisons']) : dureeFmt($f['duree']);
}

function carteSaga($s) {
    $nb = count($s['films']);
    $aVoir = $vus = 0;
    $genresSaga = [];
    foreach ($s['films'] as $f) {
        $f['statut'] === 'vu' ? $vus++ : $aVoir++;
        $genresSaga = array_merge($genresSaga, array_map('trim', explode(',', $f['genres'] ?? '')));
    }
    $img = imageTmdb($s['poster_path']);
    ?>
    <button type="button" class="card is-saga<?= $aVoir ? '' : ' is-vu' ?>" data-saga="<?= (int)$s['id'] ?>"
        <?= attrsFiltre(array_merge([$s['nom']], array_column($s['films'], 'titre')), implode(', ', array_unique(array_filter($genresSaga))), 0, $aVoir > 0, $vus > 0) ?>>
        <div class="stack">
            <div class="poster">
                <?php if ($img): imgAffiche($img); else: ?><span class="poster-empty"><?= e($s['nom']) ?></span><?php endif; ?>
                <span class="badge badge-saga"><i class="fas fa-layer-group"></i> <?= $nb ?></span>
                <?php if (!$aVoir): ?><span class="badge badge-vu" title="Tous vus"><i class="fas fa-check"></i></span><?php endif; ?>
            </div>
        </div>
        <div class="card-title"><?= e($s['nom']) ?></div>
        <div class="card-meta">Saga · <?= $nb ?> films<?= $vus && $aVoir ? " · $vus vu" . ($vus > 1 ? 's' : '') : '' ?></div>
    </button>
<?php }

function carteFilm($f) {
    $vu = $f['statut'] === 'vu';
    $enCours = $f['statut'] === 'en_cours';
    $tv = $f['type'] === 'tv';
    $img = imageTmdb($f['poster_path']);
    $meta = array_filter([annee($f['date_sortie']), longueur($f)]);
    $note = noteFmt($f['note_tmdb']);
    ?>
    <a href="pages/detailFilm.php?id=<?= (int)$f['tmdb_id'] ?>&amp;type=<?= $f['type'] ?>" class="card<?= $vu ? ' is-vu' : '' ?><?= $tv ? ' is-serie' : '' ?>" data-vt
       <?= attrsFiltre([$f['titre']], $f['genres'] ?? '', $f['duree'], $f['statut'] === 'a_voir', $vu, $f['type'], $enCours) ?>>
        <div class="poster">
            <?php if ($img): imgAffiche($img); else: ?><span class="poster-empty"><?= e($f['titre']) ?></span><?php endif; ?>
            <?php if ($note): ?><span class="badge badge-note"><i class="fas fa-star"></i> <?= $note ?></span><?php endif; ?>
            <?php if ($vu): ?><span class="badge badge-vu" title="Vu"><i class="fas fa-check"></i></span><?php endif; ?>
            <?php if (!$tv && estSurNas($f['tmdb_id'])): ?><span class="badge badge-nas" title="Sur le NAS"><i class="fas fa-hard-drive"></i></span><?php endif; ?>
            <?php if ($enCours): ?><span class="badge badge-encours" title="Saison <?= (int)$f['saison'] ?> en cours"><i class="fas fa-play"></i> S<?= (int)$f['saison'] ?></span><?php endif; ?>
            <?php if (isExtended($f['titre'])): ?><span class="badge badge-vl" title="Version longue">VL</span><?php endif; ?>
            <?php if ($tv): ?><span class="badge badge-serie"><i class="fas fa-tv"></i> Série</span><?php endif; ?>
        </div>
        <div class="card-title"><?= e($f['titre']) ?></div>
        <div class="card-meta"><?= e(implode(' · ', $meta)) ?></div>
    </a>
<?php }

enTete('', 'Watchd', 'collection', [
    'ambiance' => $heros ? imageTmdb($heros[0]['backdrop_path'], 'w300') : null,
]);
?>

<?php if ($heros): ?>
    <section class="hero<?= count($heros) > 1 ? ' is-carrousel' : '' ?>" id="hero" aria-roledescription="carrousel" aria-label="À l'affiche">
        <div class="hero-scene" id="heroScene">
            <?php foreach ($heros as $i => $h): ?>
                <?php
                $meta = array_filter([annee($h['date_sortie']), longueur($h), str_replace(',', ' ·', $h['genres'] ?? '')]);
                $logo = logoEnCache($h['type'], $h['tmdb_id']);
                $lien = 'pages/detailFilm.php?id=' . (int)$h['tmdb_id'] . '&type=' . $h['type'];
                ?>
                <article class="hero-slide<?= $i === 0 ? ' is-active' : '' ?>" aria-roledescription="diapositive" aria-label="<?= $i + 1 ?> sur <?= count($heros) ?>"
                         data-ambiance="<?= e(imageTmdb($h['backdrop_path'], 'w300')) ?>">
                    <div class="hero-bg"><div class="hero-img" style="--img: url('<?= e(imageTmdb($h['backdrop_path'], 'w1280')) ?>')"></div></div>
                    <div class="hero-content">
                        <p class="eyebrow"><?= $h['type'] === 'tv' ? 'Série · ' : '' ?><?= ['a_voir' => 'À voir ce soir', 'en_cours' => 'Saison ' . (int)$h['saison'] . ' en cours', 'vu' => 'Déjà vu, à revoir'][$h['statut']] ?></p>
                        <?php if ($logo): ?>
                            <h2 class="hero-titre-logo"><img src="<?= e(imageTmdb($logo, 'w500')) ?>" alt="<?= e($h['titre']) ?>" class="hero-logo" decoding="async"></h2>
                        <?php else: ?>
                            <h2 class="hero-title"><?= e($h['titre']) ?></h2>
                        <?php endif; ?>
                        <p class="hero-meta">
                            <?php if (noteFmt($h['note_tmdb'])): ?><span class="pill pill-note"><i class="fas fa-star"></i> <?= noteFmt($h['note_tmdb']) ?></span><?php endif; ?>
                            <span><?= e(implode('  ·  ', $meta)) ?></span>
                        </p>
                        <p class="hero-desc"><?= e($h['synopsis']) ?></p>
                        <div class="hero-actions">
                            <a href="<?= e($lien) ?>" class="btn btn-primary hero-voir" data-vt draggable="false">
                                <i class="fas fa-play"></i> Voir la fiche
                            </a>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <?php if (count($heros) > 1): ?>
            <button type="button" class="hero-fleche hero-prec" aria-label="Film précédent"><i class="fas fa-chevron-left"></i></button>
            <button type="button" class="hero-fleche hero-suiv" aria-label="Film suivant"><i class="fas fa-chevron-right"></i></button>
            <div class="hero-dots">
                <?php foreach ($heros as $i => $h): ?>
                    <button type="button" class="hero-dot<?= $i === 0 ? ' is-active' : '' ?>" aria-label="Film <?= $i + 1 ?>"></button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if (!$allFilms): ?>
    <div class="empty">
        <i class="fas fa-film"></i>
        <strong>Ta collection est vide</strong>
        Commence par ajouter les films et séries que tu veux voir.<br>
        <a href="pages/recherche.php" class="btn btn-primary"><i class="fas fa-plus"></i> Ajouter</a>
    </div>
<?php else: ?>
    <?php foreach ($rangees as $r): ?>
        <section class="rangee" id="rangee-<?= $r['id'] ?>" aria-labelledby="titre-<?= $r['id'] ?>">
            <h2 class="rangee-titre" id="titre-<?= $r['id'] ?>">
                <button type="button" class="rangee-tout"<?= isset($r['filtre']) ? ' data-statut="' . $r['filtre'] . '"' : '' ?><?= isset($r['genre']) ? ' data-genre="' . e($r['genre']) . '"' : '' ?>>
                    <?= e($r['titre']) ?> <i class="fas fa-chevron-right"></i>
                </button>
            </h2>
            <div class="rangee-piste">
                <?php foreach ($r['films'] as $f) carteFilm($f); ?>
            </div>
            <button type="button" class="rangee-fleche rangee-prec" aria-label="Défiler à gauche" tabindex="-1"><i class="fas fa-chevron-left"></i></button>
            <button type="button" class="rangee-fleche rangee-suiv" aria-label="Défiler à droite" tabindex="-1"><i class="fas fa-chevron-right"></i></button>
        </section>
        <?php if ($r['id'] === 'recents' && count($sagas) >= 2): ?>
            <section class="rangee" id="rangee-sagas" aria-labelledby="titre-sagas">
                <h2 class="rangee-titre" id="titre-sagas"><span>Sagas</span></h2>
                <div class="rangee-piste">
                    <?php foreach ($sagas as $sg) carteSaga($sg); ?>
                </div>
                <button type="button" class="rangee-fleche rangee-prec" aria-label="Défiler à gauche" tabindex="-1"><i class="fas fa-chevron-left"></i></button>
                <button type="button" class="rangee-fleche rangee-suiv" aria-label="Défiler à droite" tabindex="-1"><i class="fas fa-chevron-right"></i></button>
            </section>
        <?php endif; ?>
    <?php endforeach; ?>

    <section class="intro<?= $heros ? ' has-hero' : '' ?>">
        <p class="eyebrow">Ma collection</p>
        <?php if ($heros): ?>
            <h1 class="intro-title intro-title-court" id="collection"><span class="ligne"><span>Tout ce que j'ai</span></span></h1>
        <?php else: ?>
            <h1 class="intro-title"><span class="ligne"><span>On regarde quoi</span></span><span class="ligne"><span>ce soir ?</span></span></h1>
        <?php endif; ?>
        <div class="intro-stats">
            <span class="stat"><i class="fas fa-bookmark"></i><b><?= $nbAVoir ?></b> à voir</span>
            <?php if ($nbEnCours): ?><span class="stat"><i class="fas fa-play"></i><b><?= $nbEnCours ?></b> en cours</span><?php endif; ?>
            <span class="stat"><i class="fas fa-check"></i><b><?= $nbVus ?></b> vus</span>
            <?php if ($nbSeries): ?><span class="stat"><i class="fas fa-tv"></i><b><?= $nbSeries ?></b> série<?= $nbSeries > 1 ? 's' : '' ?></span><?php endif; ?>
            <?php if ($sagas): ?><span class="stat"><i class="fas fa-layer-group"></i><b><?= count($sagas) ?></b> sagas</span><?php endif; ?>
        </div>
    </section>

    <div class="toolbar">
        <label class="search">
            <i class="fas fa-magnifying-glass"></i>
            <input type="search" id="q" placeholder="Film, série, saga, genre…" autocomplete="off" enterkeyhint="search" aria-label="Rechercher dans ma collection">
        </label>
        <button type="button" class="filter-btn" id="ouvrirFiltres" aria-label="Filtres">
            <i class="fas fa-sliders"></i>
            <span class="filter-badge" id="nbFiltres" hidden></span>
        </button>
        <div class="segments">
            <div class="segmented" data-f="type" role="group" aria-label="Type">
                <span class="seg-indicator"></span>
                <button type="button" data-v="tout">Tout</button>
                <button type="button" data-v="movie">Films</button>
                <button type="button" data-v="tv">Séries</button>
            </div>
            <div class="segmented segmented-4" data-f="statut" role="group" aria-label="Statut">
                <span class="seg-indicator"></span>
                <button type="button" data-v="tout">Tout</button>
                <button type="button" data-v="avoir">À voir</button>
                <button type="button" data-v="encours">En cours</button>
                <button type="button" data-v="vus">Vus</button>
            </div>
        </div>
    </div>

    <p class="count" id="compteur"></p>

    <div class="grid" id="grille">
        <?php foreach ($affichage as $item): ?>
            <?php if (isset($item['film'])): carteFilm($item['film']); continue; endif; ?>
            <?php carteSaga($sagas[$item['saga']]); ?>
        <?php endforeach; ?>
    </div>

    <div class="empty" id="vide" hidden>
        <i class="fas fa-ghost"></i>
        <strong>Rien par ici</strong>
        Aucun titre ne correspond à ces filtres.<br>
        <button type="button" class="btn btn-glass" id="toutEffacer">Effacer les filtres</button>
    </div>

    <?php foreach ($sagas as $s): ?>
        <?php
        usort($s['films'], fn($a, $b) => strcmp($a['date_sortie'] ?? '', $b['date_sortie'] ?? ''));
        $vus = count(array_filter($s['films'], fn($f) => $f['statut'] === 'vu'));
        ?>
        <template id="saga-<?= (int)$s['id'] ?>" data-nom="<?= e($s['nom']) ?>" data-backdrop="<?= e(imageTmdb($s['backdrop_path'], 'w1280')) ?>"
                  data-nb="<?= count($s['films']) ?>" data-vus="<?= $vus ?>">
            <?php foreach ($s['films'] as $f) carteFilm($f); ?>
        </template>
    <?php endforeach; ?>

    <dialog class="sheet" id="sagaDialog" aria-labelledby="sagaTitre">
        <header class="saga-head" id="sagaHead">
            <div class="sheet-grab"></div>
            <button type="button" class="icon-btn" aria-label="Fermer" onclick="sagaDialog.close()"><i class="fas fa-xmark"></i></button>
            <p class="eyebrow">Saga</p>
            <h2 class="saga-title" id="sagaTitre"></h2>
            <p class="saga-info" id="sagaInfo"></p>
            <div class="progress"><span id="sagaProgression"></span></div>
        </header>
        <div class="grid" id="sagaGrille"></div>
    </dialog>

    <dialog class="sheet" id="filtresDialog" aria-labelledby="filtresTitre">
        <div class="sheet-grab"></div>
        <div class="sheet-head">
            <h2 id="filtresTitre">Filtres</h2>
            <button type="button" class="icon-btn" aria-label="Fermer" onclick="filtresDialog.close()"><i class="fas fa-xmark"></i></button>
        </div>
        <div class="sheet-body">
            <p class="sheet-label">Durée</p>
            <div class="chips">
                <button type="button" class="chip" data-f="duree" data-v="court">Moins d'1h30</button>
                <button type="button" class="chip" data-f="duree" data-v="standard">Moins de 2h</button>
                <button type="button" class="chip" data-f="duree" data-v="long">Plus de 2h</button>
            </div>
            <p class="sheet-label">Genre</p>
            <div class="chips">
                <?php foreach ($genres as $g): ?>
                    <button type="button" class="chip" data-f="genre" data-v="<?= e(mb_strtolower($g)) ?>"><?= e($g) ?></button>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="sheet-foot">
            <button type="button" class="btn btn-glass" id="reinitFiltres">Réinitialiser</button>
            <button type="button" class="btn btn-primary" onclick="filtresDialog.close()">Voir <span id="nbResultats"></span></button>
        </div>
    </dialog>

    <script>
        const st = Object.assign({ q: '', statut: 'tout', type: 'tout', duree: '', genre: '' }, store.get('watchd_filtres_v2'));
        const cartes = [...document.querySelectorAll('#grille > .card')];
        const chips = [...document.querySelectorAll('#filtresDialog .chip')];
        const segments = [...document.querySelectorAll('.segmented')];
        const inputQ = document.getElementById('q');
        const sagaDialog = document.getElementById('sagaDialog');
        const filtresDialog = document.getElementById('filtresDialog');
        const dureeOk = { court: d => d <= 90, standard: d => d <= 120, long: d => d > 120 };

        function appliquer() {
            segments.forEach(s => {
                const boutons = [...s.querySelectorAll('button')];
                s.style.setProperty('--i', boutons.findIndex(b => b.dataset.v === st[s.dataset.f]));
                boutons.forEach(b => b.setAttribute('aria-pressed', b.dataset.v === st[s.dataset.f]));
            });
            chips.forEach(b => b.setAttribute('aria-pressed', st[b.dataset.f] === b.dataset.v));

            const q = st.q.trim().toLowerCase();
            let n = 0;
            cartes.forEach(c => {
                const d = c.dataset, duree = +d.duree;
                const ok = (!q || d.titre.includes(q) || d.genres.includes(q))
                    && (!st.genre || d.genres.split(', ').includes(st.genre))
                    && (!st.duree || !duree || dureeOk[st.duree](duree))
                    && (st.type === 'tout' || d.type === st.type)
                    && (st.statut === 'tout' || d[st.statut] === '1');
                c.hidden = !ok;
                if (ok) n++;
            });

            const nbFiltres = (st.duree ? 1 : 0) + (st.genre ? 1 : 0);
            const badge = document.getElementById('nbFiltres');
            badge.textContent = nbFiltres;
            badge.hidden = !nbFiltres;
            document.getElementById('ouvrirFiltres').classList.toggle('is-active', nbFiltres > 0);

            const libelle = n + (n > 1 ? ' titres' : ' titre');
            document.getElementById('compteur').textContent = libelle;
            document.getElementById('nbResultats').textContent = libelle;
            document.getElementById('vide').hidden = n > 0;
            store.set('watchd_filtres_v2', st);
        }

        segments.forEach(s => s.addEventListener('click', e => {
            const b = e.target.closest('button');
            if (b) { st[s.dataset.f] = b.dataset.v; appliquer(); }
        }));
        filtresDialog.addEventListener('click', e => {
            if (e.target === filtresDialog) return filtresDialog.close();
            const b = e.target.closest('.chip');
            if (b) { st[b.dataset.f] = st[b.dataset.f] === b.dataset.v ? '' : b.dataset.v; appliquer(); }
        });
        document.getElementById('ouvrirFiltres').addEventListener('click', () => filtresDialog.showModal());
        document.getElementById('reinitFiltres').addEventListener('click', () => { st.duree = st.genre = ''; appliquer(); });
        document.getElementById('toutEffacer').addEventListener('click', () => {
            Object.assign(st, { q: '', statut: 'tout', type: 'tout', duree: '', genre: '' });
            inputQ.value = '';
            appliquer();
        });
        inputQ.addEventListener('input', () => { st.q = inputQ.value; appliquer(); });

        // Sagas
        function ouvrirSaga(id) {
            const t = document.getElementById('saga-' + id);
            if (!t) return;
            const d = t.dataset;
            document.getElementById('sagaTitre').textContent = d.nom;
            document.getElementById('sagaInfo').textContent = `${d.nb} films · ${d.vus} vu${d.vus > 1 ? 's' : ''}`;
            document.getElementById('sagaHead').style.setProperty('--img', d.backdrop ? `url("${d.backdrop}")` : 'none');
            const barre = document.getElementById('sagaProgression');
            barre.style.width = 0;
            const grille = document.getElementById('sagaGrille');
            grille.replaceChildren(t.content.cloneNode(true));
            sagaDialog.showModal();
            grille.scrollTop = 0;
            vague(grille.querySelectorAll('.card'), 0.15);
            requestAnimationFrame(() => requestAnimationFrame(() => barre.style.width = (d.vus / d.nb * 100) + '%'));
            store.set('watchd_saga', id);
        }
        document.getElementById('grille').addEventListener('click', e => {
            const s = e.target.closest('[data-saga]');
            if (s) ouvrirSaga(s.dataset.saga);
        });
        sagaDialog.addEventListener('click', e => { if (e.target === sagaDialog) sagaDialog.close(); });
        sagaDialog.addEventListener('close', () => store.del('watchd_saga'));

        // ---------- Carrousel façon app TV ----------
        // pos = film affiché (décimal pendant un glissement). Chaque diapositive se place selon sa distance
        // à pos, en boucle ; son image glisse moitié moins vite (parallaxe). La barre de progression
        // du point actif déclenche le film suivant, et se met en pause au survol, au doigt ou hors écran.
        const hero = document.getElementById('hero');
        const slides = [...document.querySelectorAll('.hero-slide')];
        const dots = [...document.querySelectorAll('.hero-dot')];
        const ambiance = document.getElementById('ambiance');
        const n = slides.length;
        let pos = 0, courant = 0, anim = null, texteVisible = 1;
        const boucle = d => ((d % n) + n + n / 2) % n - n / 2; // distance la plus courte, entre -n/2 et n/2
        const contenus = slides.map(s => s.querySelector('.hero-content'));
        const images = slides.map(s => s.querySelector('.hero-img'));
        function placer() {
            slides.forEach((s, i) => {
                const d = n > 1 ? boucle(i - pos) : 0, ad = Math.abs(d);
                s.classList.toggle('is-proche', ad < 1);
                if (ad >= 1) return;
                s.style.translate = `${(d * 100).toFixed(3)}% 0`;
                images[i].style.translate = `${(-d * 50).toFixed(3)}% 0`;
                contenus[i].style.opacity = (Math.max(0, 1 - ad * 2.2) * texteVisible).toFixed(3);
                contenus[i].style.translate = `${(-d * 18).toFixed(2)}% 0`;
            });
        }
        function activer(i) {
            i = ((i % n) + n) % n;
            if (i === courant) return;
            slides[courant].classList.remove('is-active');
            dots[courant]?.classList.remove('is-active');
            courant = i;
            hero.classList.add('a-bouge'); // l'entrée de la page ne se rejoue plus
            const s = slides[courant];
            s.classList.add('is-active');
            s.classList.remove('vient-darriver'); void s.offsetWidth; s.classList.add('vient-darriver');
            dots[courant]?.classList.add('is-active');
            if (ambiance) ambiance.style.backgroundImage = `url("${s.dataset.ambiance}")`;
        }
        // Glissement vers une cible : décélération longue (courbe des transitions d'Apple TV)
        function allerA(cible, duree = 900) {
            cancelAnimationFrame(anim);
            activer(Math.round(cible));
            if (calme) { pos = cible; placer(); return; }
            const depart = pos, t0 = performance.now();
            const pas = t => {
                const k = Math.min(1, (t - t0) / duree);
                const e = 1 - Math.pow(1 - k, 4);
                pos = depart + (cible - depart) * e;
                placer();
                if (k < 1) anim = requestAnimationFrame(pas);
                else { pos = ((Math.round(cible) % n) + n) % n; placer(); }
            };
            anim = requestAnimationFrame(pas);
        }
        const suivant = () => allerA(Math.round(pos) + 1);
        const precedent = () => allerA(Math.round(pos) - 1);

        if (hero && n > 1) {
            placer();
            dots.forEach((d, i) => {
                d.addEventListener('click', () => allerA(Math.round(pos) + boucle(i - Math.round(pos))));
                d.addEventListener('animationend', e => { if (e.animationName === 'progression') suivant(); });
            });
            hero.querySelector('.hero-prec').addEventListener('click', precedent);
            hero.querySelector('.hero-suiv').addEventListener('click', suivant);
            hero.addEventListener('keydown', e => {
                if (e.key === 'ArrowRight') suivant();
                if (e.key === 'ArrowLeft') precedent();
            });
            // Glisser au doigt (ou à la souris) : l'image suit, un geste vif suffit pour changer de film
            let depart = null, finGlisse = 0;
            // Un clic juste après un glissement n'ouvre pas la fiche
            hero.addEventListener('click', ev => {
                if (performance.now() - finGlisse < 350) { ev.preventDefault(); ev.stopPropagation(); }
            }, { capture: true });
            hero.addEventListener('pointerdown', e => {
                if (e.button !== 0) return;
                depart = { x: e.clientX, y: e.clientY, pos, t: performance.now(), glisse: false, id: e.pointerId };
            });
            hero.addEventListener('pointermove', e => {
                if (!depart || e.pointerId !== depart.id) return;
                const dx = e.clientX - depart.x, dy = e.clientY - depart.y;
                if (!depart.glisse) {
                    if (Math.abs(dy) > 10 && Math.abs(dy) > Math.abs(dx)) { depart = null; return; } // on fait défiler la page
                    if (Math.abs(dx) < 8) return;
                    depart.glisse = true;
                    cancelAnimationFrame(anim);
                    depart.pos = pos;
                    depart.x = e.clientX;
                    hero.classList.add('is-tenu');
                    hero.setPointerCapture(e.pointerId);
                }
                pos = depart.pos - (e.clientX - depart.x) / hero.clientWidth;
                placer();
                depart.vx = (e.clientX - (depart.dernierX ?? e.clientX)) / Math.max(1, performance.now() - (depart.dernierT ?? 0));
                depart.dernierX = e.clientX; depart.dernierT = performance.now();
            });
            const lacher = () => {
                if (!depart) return;
                const d = depart; depart = null;
                hero.classList.remove('is-tenu');
                if (!d.glisse) return;
                finGlisse = performance.now();
                const vite = Math.abs(d.vx ?? 0) > 0.35;
                let cible = vite ? (d.vx < 0 ? Math.floor(pos) + 1 : Math.ceil(pos) - 1) : Math.round(pos);
                if (Math.abs(cible - d.pos) > 1) cible = d.pos + Math.sign(cible - d.pos);
                allerA(cible, 650);
            };
            hero.addEventListener('pointerup', lacher);
            hero.addEventListener('pointercancel', lacher);
            // Sur PC, le survol met le défilement automatique en pause
            hero.addEventListener('pointerenter', e => { if (e.pointerType === 'mouse') hero.classList.add('is-tenu'); });
            hero.addEventListener('pointerleave', e => { if (e.pointerType === 'mouse') hero.classList.remove('is-tenu'); });
        }

        // Défilement de la page : le carrousel recule plus lentement que le contenu et s'efface
        if (hero) {
            const scene = document.getElementById('heroScene');
            let prevu = false;
            const surDefilement = () => {
                prevu = false;
                const h = hero.offsetHeight, y = Math.min(scrollY, h);
                if (!calme) scene.style.translate = `0 ${(y * 0.42).toFixed(1)}px`;
                scene.style.opacity = (1 - Math.min(0.9, y / h * 1.1)).toFixed(3);
                // Le texte s'efface avant que les rangées ne passent dessus
                texteVisible = Math.max(0, 1 - y / (h * 0.32));
                placer();
                hero.classList.toggle('is-pause', y > h * 0.55 || document.hidden);
            };
            addEventListener('scroll', () => { if (!prevu) { prevu = true; requestAnimationFrame(surDefilement); } }, { passive: true });
            document.addEventListener('visibilitychange', surDefilement);
            surDefilement();
        }

        // ---------- Rangées ----------
        document.querySelectorAll('.rangee').forEach((r, i) => {
            r.style.setProperty('--r', i);
            const piste = r.querySelector('.rangee-piste');
            const prec = r.querySelector('.rangee-prec'), suiv = r.querySelector('.rangee-suiv');
            const maj = () => {
                prec.disabled = piste.scrollLeft < 8;
                suiv.disabled = piste.scrollLeft > piste.scrollWidth - piste.clientWidth - 8;
            };
            const page = sens => piste.scrollBy({ left: sens * piste.clientWidth * 0.8, behavior: calme ? 'auto' : 'smooth' });
            prec.addEventListener('click', () => page(-1));
            suiv.addEventListener('click', () => page(1));
            piste.addEventListener('scroll', maj, { passive: true });
            maj();
        });
        // Le titre d'une rangée mène à la collection filtrée
        document.querySelectorAll('.rangee-tout').forEach(b => b.addEventListener('click', () => {
            Object.assign(st, { q: '', type: 'tout', duree: '', genre: '', statut: b.dataset.statut || 'tout' });
            if (b.dataset.genre) st.genre = b.dataset.genre;
            inputQ.value = '';
            appliquer();
            document.getElementById('collection')?.scrollIntoView({ behavior: calme ? 'auto' : 'smooth', block: 'start' });
        }));
        document.querySelectorAll('.rangee [data-saga]').forEach(b => b.addEventListener('click', () => ouvrirSaga(b.dataset.saga)));

        // Mémoire du scroll : sauvegardé en ouvrant une fiche, restauré au retour
        document.addEventListener('click', e => {
            if (e.target.closest('a.card')) store.set('watchd_scroll', scrollY);
        });
        // Retour arrière depuis une fiche modifiée : on recharge pour afficher le nouveau statut
        addEventListener('pageshow', e => {
            if (e.persisted && store.get('watchd_modifie')) { store.del('watchd_modifie'); location.reload(); }
        });

        store.del('watchd_modifie');
        inputQ.value = st.q;
        appliquer();
        const saga = store.get('watchd_saga');
        if (saga) ouvrirSaga(saga);
        const y = store.get('watchd_scroll');
        if (y) { requestAnimationFrame(() => scrollTo(0, y)); store.del('watchd_scroll'); }
    </script>
<?php endif; ?>

<?php piedDePage('', 'collection'); ?>
