<?php
// On n'a plus besoin des identifiants MySQL de secrets.php
require_once __DIR__ . '/../secrets.php';
require_once __DIR__ . '/securite.php';

// Définition du chemin vers le fichier de base de données
// Il sera stocké dans le dossier 'data' à la racine du site
$dbPath = __DIR__ . '/../data/watchd.sqlite';

try {
    // Connexion SPÉCIFIQUE pour SQLite (Mode fichier)
    $pdo = new PDO('sqlite:' . $dbPath);

    // Configuration des options d'erreur et de récupération
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    // Important pour SQLite : activer la gestion des clés étrangères
    $pdo->exec("PRAGMA foreign_keys = ON;");
    // Plusieurs requêtes simultanées (pages + vérification des téléchargements en arrière-plan) :
    // on attend jusqu'à 5 s un verrou au lieu d'échouer sur « database is locked », et le mode WAL
    // laisse les lectures continuer pendant qu'une écriture a lieu.
    $pdo->exec("PRAGMA busy_timeout = 5000;");
    $pdo->exec("PRAGMA journal_mode = WAL;");
    $pdo->exec("PRAGMA synchronous = NORMAL;");

    // Version du schéma : lue une seule fois par requête (et non une fois par migration)
    $version = (int)$pdo->query("PRAGMA user_version")->fetchColumn();

    // Migration v1 : les séries rejoignent les films. Un film et une série peuvent avoir le même
    // tmdb_id, l'unicité passe donc sur (type, tmdb_id) : SQLite impose de reconstruire les tables.
    // type = 'movie' | 'tv' (les valeurs de TMDB), saisons = nombre de saisons d'une série.
    if ($version < 1) {
        $tables = [
            'films_a_voir' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL DEFAULT \'movie\', saga_id INTEGER REFERENCES sagas(id),
                tmdb_id INTEGER NOT NULL, titre TEXT NOT NULL, titre_original TEXT, genres TEXT, duree INTEGER, saisons INTEGER,
                note_tmdb REAL, synopsis TEXT, tagline TEXT, date_sortie TEXT, poster_path TEXT, backdrop_path TEXT, chemin_fichier TEXT,
                vu INTEGER DEFAULT 0, date_ajout DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE (type, tmdb_id)',
            // Avis perso, à part des films : ils survivent aux allers-retours « vu » / « à voir »
            'avis' => 'type TEXT NOT NULL DEFAULT \'movie\', tmdb_id INTEGER NOT NULL, note INTEGER CHECK (note BETWEEN 1 AND 10),
                commentaire TEXT, date_maj DATETIME DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (type, tmdb_id)',
        ];
        $tables['films_vus'] = $tables['films_a_voir'];
        $anciennes = [
            'films_a_voir' => 'id, saga_id, tmdb_id, titre, titre_original, genres, duree, note_tmdb, synopsis, tagline, date_sortie, poster_path, backdrop_path, chemin_fichier, vu, date_ajout',
            'avis' => 'tmdb_id, note, commentaire, date_maj',
        ];
        $anciennes['films_vus'] = $anciennes['films_a_voir'];

        // En cas d'erreur, la connexion se ferme sans COMMIT : SQLite annule tout
        $pdo->beginTransaction();
        foreach ($tables as $t => $def) {
            $pdo->exec("CREATE TABLE {$t}_v1 ($def)");
            if ($pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '$t'")->fetchColumn()) {
                $pdo->exec("INSERT INTO {$t}_v1 ({$anciennes[$t]}) SELECT {$anciennes[$t]} FROM $t");
                $pdo->exec("DROP TABLE $t"); // emporte aussi l'ancien trigger_bascule_vu, inutilisé
            }
            $pdo->exec("ALTER TABLE {$t}_v1 RENAME TO $t");
        }
        $pdo->exec("PRAGMA user_version = 1");
        $pdo->commit();
        $version = 1;
    }

    // Migration v2 : saison = saison en cours d'une série (NULL = pas commencée).
    // Une série « à voir » avec une saison est « en cours ».
    if ($version < 2) {
        $pdo->beginTransaction();
        $pdo->exec("ALTER TABLE films_a_voir ADD COLUMN saison INTEGER");
        $pdo->exec("ALTER TABLE films_vus ADD COLUMN saison INTEGER");
        $pdo->exec("PRAGMA user_version = 2");
        $pdo->commit();
        $version = 2;
    }

    // Migration v3 : notifications génériques (« arrivées récentes »). N'importe quelle source peut
    // en créer (Radarr, Watchd lui-même...) via modele/notifications.php.
    // cle = identifiant unique fourni par la source : si le même événement arrive deux fois
    // (Radarr qui renvoie le webhook, par exemple), INSERT OR IGNORE évite le doublon.
    if ($version < 3) {
        $pdo->beginTransaction();
        $pdo->exec("CREATE TABLE notifications (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            type TEXT NOT NULL,              -- 'arrivee', 'test'... : décide de l'icône
            source TEXT NOT NULL,            -- 'radarr', 'watchd'...
            titre TEXT NOT NULL,
            message TEXT,
            media_type TEXT,                 -- 'movie' | 'tv' (comme TMDB), NULL si pas lié à un média
            tmdb_id INTEGER,
            image TEXT,                      -- URL complète d'une affiche
            cle TEXT UNIQUE,
            lu INTEGER NOT NULL DEFAULT 0,
            date_creation DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE INDEX idx_notifications_date ON notifications (date_creation DESC)");
        $pdo->exec("PRAGMA user_version = 3");
        $pdo->commit();
        $version = 3;
    }

} catch (PDOException $e) {
    // Si le dossier n'existe pas ou qu'il y a un problème de droit.
    // Le détail (chemins, requête) va dans les logs du serveur, jamais à l'écran d'un visiteur.
    error_log('Watchd : erreur SQLite : ' . $e->getMessage());
    http_response_code(500);
    die("Erreur de base de données. Vérifie que le dossier data/ existe et qu'il est accessible en écriture.");
}
?>