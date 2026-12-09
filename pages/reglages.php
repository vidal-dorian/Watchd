<?php
// pages/reglages.php - Réglages : raccourcis vers les autres services de la maison (NAS...).
require_once __DIR__ . '/../modele/connexionBd.php';
require_once __DIR__ . '/../modele/liens.php';
require_once __DIR__ . '/layout.php';

// Formulaires : on traite, puis on redirige (Post/Redirect/Get) pour qu'un F5 ne renvoie rien
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    $msg = null;
    if ($action === 'supprimer' && $id) {
        supprimerLien($pdo, $id);
        $msg = 'Lien supprimé';
    } elseif ($action === 'ajouter' || ($action === 'modifier' && $id)) {
        $r = validerLien($_POST['nom'] ?? '', $_POST['url'] ?? '');
        if (is_string($r)) {
            $msg = '!' . $r;
        } elseif ($action === 'ajouter') {
            ajouterLien($pdo, ...$r);
            $msg = 'Lien ajouté';
        } else {
            modifierLien($pdo, $id, ...$r);
            $msg = 'Lien modifié';
        }
    }
    header('Location: reglages.php' . ($msg ? '?msg=' . rawurlencode($msg) : ''));
    exit;
}

$liens = tousLesLiens($pdo);
$msg = $_GET['msg'] ?? '';

enTete('../', 'Réglages - Watchd', 'reglages');
?>

<header class="page-head">
    <p class="eyebrow">Réglages</p>
    <h1 class="page-title">Raccourcis</h1>
</header>

<div class="reglages">
    <p class="reglages-note">
        <i class="fas fa-house-signal"></i>
        Ces liens s'ouvrent dans un nouvel onglet. Une adresse locale (192.168.x.x) ne marche que depuis
        le réseau de la maison, ou à distance avec un VPN.
    </p>

    <?php if (!$liens): ?>
        <div class="empty">
            <i class="fas fa-link"></i>
            <strong>Aucun raccourci</strong>
            Ajoute l'adresse d'un service ci-dessous.
        </div>
    <?php else: ?>
        <ul class="liens">
            <?php foreach ($liens as $l): ?>
                <li class="lien">
                    <a class="lien-ouvrir" href="<?= e($l['url']) ?>" target="_blank" rel="noopener noreferrer">
                        <span class="lien-icone"><i class="fas fa-server"></i></span>
                        <span class="lien-texte">
                            <strong><?= e($l['nom']) ?></strong>
                            <span><?= e(preg_replace('#^https?://|/$#', '', $l['url'])) ?></span>
                        </span>
                        <i class="fas fa-arrow-up-right-from-square lien-fleche"></i>
                    </a>
                    <details class="lien-edition">
                        <summary class="icon-btn" aria-label="Modifier <?= e($l['nom']) ?>"><i class="fas fa-pen"></i></summary>
                        <form method="post" class="lien-form">
                            <input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
                            <label>Nom<input name="nom" value="<?= e($l['nom']) ?>" required maxlength="60"></label>
                            <label>Adresse<input name="url" value="<?= e($l['url']) ?>" required inputmode="url" autocomplete="off"></label>
                            <div class="lien-actions">
                                <button class="btn btn-glass btn-danger" name="action" value="supprimer" formnovalidate
                                        onclick="return confirm('Supprimer ce raccourci ?')"><i class="fas fa-trash"></i> Supprimer</button>
                                <button class="btn btn-primary" name="action" value="modifier"><i class="fas fa-check"></i> Enregistrer</button>
                            </div>
                        </form>
                    </details>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <h2 class="section-title">Ajouter un raccourci</h2>
    <form method="post" class="lien-form lien-form-ajout">
        <label>Nom<input name="nom" placeholder="Ex. : NAS" required maxlength="60"></label>
        <label>Adresse<input name="url" placeholder="http://192.168.1.35:8080/" required inputmode="url" autocomplete="off"></label>
        <div class="lien-actions">
            <button class="btn btn-primary" name="action" value="ajouter"><i class="fas fa-plus"></i> Ajouter</button>
        </div>
    </form>
</div>

<?php if ($msg !== ''): ?>
    <script>
        toast(<?= json_encode(ltrim($msg, '!')) ?>, <?= $msg[0] === '!' ? 'true' : 'false' ?>);
        history.replaceState(null, '', 'reglages.php');
    </script>
<?php endif; ?>

<?php piedDePage('../', 'reglages'); ?>
