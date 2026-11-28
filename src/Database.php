<?php

final class Database
{
    /** Bump when the schema changes, and add a migrateToVn() step. */
    const SCHEMA_VERSION = 5;

    /** @var PDO|null */
    private static $pdo = null;

    public static function connection(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $dir = dirname(TC_DB_PATH);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $pdo = new PDO('sqlite:' . TC_DB_PATH);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');

        $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
        if ($version < self::SCHEMA_VERSION) {
            self::upgrade($pdo, $version);
        }
        $pdo->exec('PRAGMA foreign_keys = ON');
        self::$pdo = $pdo;
        return $pdo;
    }

    private static function upgrade(PDO $pdo, int $version): void
    {
        // Anything worth keeping is copied before any upgrade step runs.
        if (self::tableExists($pdo, 'sets') || self::tableExists($pdo, 'items')) {
            self::backup($pdo, $version);
        }
        // A database from before version 3 still has the LEGO-only `sets` table.
        if (self::tableExists($pdo, 'sets')) {
            // Version 1 never set user_version; recognise it by a sets table without collection_id.
            if ($version === 0 && !self::columnExists($pdo, 'sets', 'collection_id')) {
                self::migrateToV2($pdo);
            }
            self::migrateToV3($pdo);
        }
        if (self::tableExists($pdo, 'locations') && !self::columnExists($pdo, 'locations', 'owner_user_id')) {
            self::migrateToV4($pdo);
        }
        if (self::tableExists($pdo, 'users') && self::columnNotNull($pdo, 'users', 'google_sub')) {
            self::migrateToV5($pdo);
        }
        $sql = file_get_contents(TC_SCHEMA_PATH);
        if ($sql === false) {
            throw new RuntimeException('Schema file is missing.');
        }
        $pdo->exec($sql);
        $pdo->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
    }

    /**
     * Version 1 had one shared inventory. Move it into collection 1 ("Household"),
     * which the first address in TC_ALLOWED_EMAILS claims on first sign-in.
     * SQLite can't change UNIQUE constraints in place, so sets and locations are
     * rebuilt (SQLite's documented 12-step procedure), all in one transaction.
     */
    private static function migrateToV2(PDO $pdo): void
    {
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('BEGIN IMMEDIATE'); // takes the write lock now, so two first requests can't both upgrade
        try {
            if (self::columnExists($pdo, 'sets', 'collection_id')) {
                $pdo->exec('COMMIT'); // another request finished the upgrade while we waited
                return;
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS collections (
                id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')))");
            $pdo->exec("INSERT INTO collections (id, name) VALUES (1, 'Household')");

            $pdo->exec("CREATE TABLE locations_v2 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                collection_id INTEGER NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
                name TEXT NOT NULL COLLATE NOCASE, note TEXT,
                created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
                UNIQUE (collection_id, name))");
            $pdo->exec('INSERT INTO locations_v2 (id, collection_id, name, note, created_at)
                        SELECT id, 1, name, note, created_at FROM locations');

            $pdo->exec("CREATE TABLE sets_v2 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                collection_id INTEGER NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
                set_num TEXT NOT NULL, name TEXT NOT NULL, year INTEGER, theme TEXT, subtheme TEXT,
                num_parts INTEGER, image_url TEXT, barcode TEXT,
                quantity INTEGER NOT NULL DEFAULT 1 CHECK (quantity >= 0),
                condition TEXT NOT NULL DEFAULT '' CHECK (condition IN ('','sealed','built','in_bin','partial','missing')),
                notes TEXT,
                location_id INTEGER REFERENCES locations(id) ON DELETE SET NULL,
                session_id INTEGER REFERENCES capture_sessions(id) ON DELETE SET NULL,
                added_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
                updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
                UNIQUE (collection_id, set_num))");
            $pdo->exec('INSERT INTO sets_v2 (id, collection_id, set_num, name, year, theme, subtheme, num_parts,
                            image_url, barcode, quantity, condition, notes, location_id, session_id, added_at, updated_at)
                        SELECT id, 1, set_num, name, year, theme, subtheme, num_parts,
                            image_url, barcode, quantity, condition, notes, location_id, session_id, added_at, updated_at
                          FROM sets');

            $pdo->exec('DROP TABLE sets');
            $pdo->exec('DROP TABLE locations');
            $pdo->exec('ALTER TABLE locations_v2 RENAME TO locations');
            $pdo->exec('ALTER TABLE sets_v2 RENAME TO sets');

            $pdo->exec('ALTER TABLE capture_sessions ADD COLUMN collection_id INTEGER REFERENCES collections(id) ON DELETE CASCADE');
            $pdo->exec('UPDATE capture_sessions SET collection_id = 1');

            $bad = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
            if ($bad) {
                throw new RuntimeException('Upgrade found broken references; nothing was changed.');
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * A complete copy of the database next to it, e.g. bricks.v2-backup-20261128-153000.db,
     * taken before an upgrade changes anything. If the copy can't be made, the upgrade
     * doesn't run. A copy another request already made this second counts.
     */
    private static function backup(PDO $pdo, int $version): void
    {
        $base = preg_replace('/\.(db|sqlite3?)$/i', '', TC_DB_PATH);
        $file = $base . '.v' . max(1, $version) . '-backup-' . gmdate('Ymd-His') . '.db';
        if (is_file($file)) {
            return;
        }
        try {
            $st = $pdo->prepare('VACUUM INTO :f');
            $st->execute([':f' => $file]);
        } catch (Throwable $e) {
            if (!is_file($file)) {
                throw new RuntimeException('Couldn\'t back up the database before upgrading it, so it was left as it was: ' . $e->getMessage());
            }
        }
    }

    /**
     * Version 3 makes the catalog work for any kind of thing, not just LEGO sets:
     * - collections get a kind ('lego' for every existing one)
     * - sets become items: set_num -> identifier, name -> title, and theme, subtheme
     *   and num_parts move into the details JSON. Ids are kept.
     * - capture_items: kind ('barcode'|'set') becomes input_type ('barcode'|'identifier');
     *   kind now names the kind of thing; set fields move the same way as for items
     * - set_cache becomes lookup_cache (kind 'lego'); barcode_map gains a kind;
     *   themes becomes lego_themes
     * All in one transaction: it either completes or changes nothing.
     */
    private static function migrateToV3(PDO $pdo): void
    {
        $legoDetails = "json_object('theme', theme, 'subtheme', subtheme, 'num_parts', num_parts)";
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (!self::tableExists($pdo, 'sets')) {
                $pdo->exec('COMMIT'); // another request finished the upgrade while we waited
                return;
            }

            if (!self::columnExists($pdo, 'collections', 'kind')) {
                $pdo->exec("ALTER TABLE collections ADD COLUMN kind TEXT NOT NULL DEFAULT 'lego'");
            }

            // sets -> items
            $pdo->exec("CREATE TABLE items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                collection_id INTEGER NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
                kind TEXT NOT NULL, identifier TEXT, title TEXT NOT NULL, creator TEXT, year INTEGER,
                image_url TEXT, barcode TEXT,
                quantity INTEGER NOT NULL DEFAULT 1 CHECK (quantity >= 0),
                condition TEXT NOT NULL DEFAULT '', notes TEXT, details TEXT NOT NULL DEFAULT '{}',
                location_id INTEGER REFERENCES locations(id) ON DELETE SET NULL,
                session_id INTEGER REFERENCES capture_sessions(id) ON DELETE SET NULL,
                added_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
                updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')))");
            $pdo->exec("INSERT INTO items (id, collection_id, kind, identifier, title, creator, year, image_url, barcode,
                            quantity, condition, notes, details, location_id, session_id, added_at, updated_at)
                        SELECT id, collection_id, 'lego', set_num, name, NULL, year, image_url, barcode,
                            quantity, condition, notes, $legoDetails, location_id, session_id, added_at, updated_at
                          FROM sets");
            self::carrySequence($pdo, 'sets', 'items');
            $pdo->exec('DROP TABLE sets');

            // capture_items, rebuilt in place
            if (self::tableExists($pdo, 'capture_items')) {
                $pdo->exec("CREATE TABLE capture_items_v3 (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    session_id INTEGER NOT NULL REFERENCES capture_sessions(id) ON DELETE CASCADE,
                    raw_value TEXT NOT NULL,
                    input_type TEXT NOT NULL CHECK (input_type IN ('barcode','identifier')),
                    item_key TEXT NOT NULL,
                    source TEXT NOT NULL DEFAULT 'scan' CHECK (source IN ('scan','typed','import')),
                    status TEXT NOT NULL DEFAULT 'pending'
                        CHECK (status IN ('pending','found','not_found','duplicate','error')),
                    kind TEXT NOT NULL, identifier TEXT, match_source TEXT, title TEXT, creator TEXT,
                    year INTEGER, image_url TEXT, details TEXT NOT NULL DEFAULT '{}', upc_title TEXT,
                    qty INTEGER NOT NULL DEFAULT 1 CHECK (qty BETWEEN 0 AND 99), message TEXT,
                    scanned_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
                    resolved_at TEXT)");
                $pdo->exec("INSERT INTO capture_items_v3 (id, session_id, raw_value, input_type, item_key, source, status,
                                kind, identifier, match_source, title, creator, year, image_url, details, upc_title,
                                qty, message, scanned_at, resolved_at)
                            SELECT id, session_id, raw_value,
                                CASE kind WHEN 'set' THEN 'identifier' ELSE 'barcode' END, item_key, source, status,
                                'lego', set_num,
                                CASE match_source WHEN 'set_number' THEN 'identifier' ELSE match_source END,
                                name, NULL, year, image_url,
                                CASE WHEN set_num IS NULL THEN '{}' ELSE $legoDetails END,
                                upc_title, qty, message, scanned_at, resolved_at
                              FROM capture_items");
                self::carrySequence($pdo, 'capture_items', 'capture_items_v3');
                $pdo->exec('DROP TABLE capture_items');
                $pdo->exec('ALTER TABLE capture_items_v3 RENAME TO capture_items');
            }

            // set_cache -> lookup_cache
            $pdo->exec("CREATE TABLE IF NOT EXISTS lookup_cache (
                kind TEXT NOT NULL, key TEXT NOT NULL, found INTEGER NOT NULL DEFAULT 0,
                data_json TEXT, raw_json TEXT,
                cached_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
                PRIMARY KEY (kind, key))");
            if (self::tableExists($pdo, 'set_cache')) {
                $pdo->exec("INSERT OR REPLACE INTO lookup_cache (kind, key, found, data_json, raw_json, cached_at)
                            SELECT 'lego', set_num, found,
                                CASE WHEN found = 1 THEN json_object('identifier', set_num, 'title', name,
                                    'creator', NULL, 'year', year, 'image_url', image_url,
                                    'details', $legoDetails) END,
                                raw_json, cached_at
                              FROM set_cache");
                $pdo->exec('DROP TABLE set_cache');
            }

            // barcode_map gains a kind
            if (self::tableExists($pdo, 'barcode_map') && !self::columnExists($pdo, 'barcode_map', 'kind')) {
                $pdo->exec("CREATE TABLE barcode_map_v3 (
                    gtin TEXT NOT NULL, kind TEXT NOT NULL, identifier TEXT NOT NULL,
                    source TEXT NOT NULL CHECK (source IN ('upcitemdb','user')),
                    updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
                    PRIMARY KEY (gtin, kind))");
                $pdo->exec("INSERT INTO barcode_map_v3 (gtin, kind, identifier, source, updated_at)
                            SELECT gtin, 'lego', set_num, source, updated_at FROM barcode_map");
                $pdo->exec('DROP TABLE barcode_map');
                $pdo->exec('ALTER TABLE barcode_map_v3 RENAME TO barcode_map');
            }

            if (self::tableExists($pdo, 'themes') && !self::tableExists($pdo, 'lego_themes')) {
                $pdo->exec('ALTER TABLE themes RENAME TO lego_themes');
            }

            $bad = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
            if ($bad) {
                throw new RuntimeException('Upgrade found broken references; nothing was changed.');
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Version 4 shares locations between collections: a location belongs to the person
     * who owns the collection it was made in, and all their collections use it. Locations
     * with the same name (ignoring case) under one owner become one; cards and batches
     * that pointed at a merged one point at the one kept (the oldest). A collection with
     * no owner yet (the pre-accounts inventory, before its admin claims it) keeps its
     * locations to itself until then. One transaction, like the other upgrades.
     */
    private static function migrateToV4(PDO $pdo): void
    {
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (self::columnExists($pdo, 'locations', 'owner_user_id')) {
                $pdo->exec('COMMIT'); // another request finished the upgrade while we waited
                return;
            }
            $pdo->exec("CREATE TABLE locations_v4 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                owner_user_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
                collection_id INTEGER REFERENCES collections(id) ON DELETE CASCADE,
                name TEXT NOT NULL COLLATE NOCASE, note TEXT,
                created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
                CHECK ((owner_user_id IS NULL) <> (collection_id IS NULL)))");
            $rows = $pdo->query(
                "SELECT l.id, l.collection_id, l.name, l.note, l.created_at,
                        (SELECT MIN(m.user_id) FROM collection_members m
                          WHERE m.collection_id = l.collection_id AND m.role = 'owner' AND m.user_id IS NOT NULL) AS owner
                   FROM locations l ORDER BY l.id"
            )->fetchAll();
            $ins = $pdo->prepare('INSERT INTO locations_v4 (id, owner_user_id, collection_id, name, note, created_at)
                                  VALUES (:id, :o, :c, :n, :note, :t)');
            $note = $pdo->prepare('UPDATE locations_v4 SET note = :note WHERE id = :id AND note IS NULL');
            $moveItems = $pdo->prepare('UPDATE items SET location_id = :keep WHERE location_id = :gone');
            $moveBatches = $pdo->prepare('UPDATE capture_sessions SET location_id = :keep WHERE location_id = :gone');
            $kept = [];
            foreach ($rows as $r) {
                $scope = $r['owner'] !== null ? 'u' . $r['owner'] : 'c' . $r['collection_id'];
                $key = $scope . "\n" . strtolower((string)$r['name']);
                if (isset($kept[$key])) {
                    $keep = $kept[$key];
                    $moveItems->execute([':keep' => $keep, ':gone' => $r['id']]);
                    $moveBatches->execute([':keep' => $keep, ':gone' => $r['id']]);
                    $note->execute([':note' => $r['note'], ':id' => $keep]);
                    continue;
                }
                $ins->execute([
                    ':id' => $r['id'], ':o' => $r['owner'], ':c' => $r['owner'] === null ? $r['collection_id'] : null,
                    ':n' => $r['name'], ':note' => $r['note'], ':t' => $r['created_at'],
                ]);
                $kept[$key] = (int)$r['id'];
            }
            self::carrySequence($pdo, 'locations', 'locations_v4');
            $pdo->exec('DROP TABLE locations');
            $pdo->exec('ALTER TABLE locations_v4 RENAME TO locations');

            $bad = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
            if ($bad) {
                throw new RuntimeException('Upgrade found broken references; nothing was changed.');
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Version 5 adds sign-in by emailed link, so an account no longer needs a Google id:
     * users.google_sub may be NULL. SQLite can't drop NOT NULL in place, so the table is
     * rebuilt with the same rows and ids. The login_links table comes from schema.sql.
     */
    private static function migrateToV5(PDO $pdo): void
    {
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (!self::columnNotNull($pdo, 'users', 'google_sub')) {
                $pdo->exec('COMMIT'); // another request finished the upgrade while we waited
                return;
            }
            $pdo->exec("CREATE TABLE users_v5 (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                google_sub TEXT UNIQUE,
                email TEXT NOT NULL COLLATE NOCASE, name TEXT, picture TEXT,
                created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')),
                last_login_at TEXT)");
            $pdo->exec('INSERT INTO users_v5 (id, google_sub, email, name, picture, created_at, last_login_at)
                        SELECT id, google_sub, email, name, picture, created_at, last_login_at FROM users');
            self::carrySequence($pdo, 'users', 'users_v5');
            $pdo->exec('DROP TABLE users');
            $pdo->exec('ALTER TABLE users_v5 RENAME TO users');

            $bad = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
            if ($bad) {
                throw new RuntimeException('Upgrade found broken references; nothing was changed.');
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /** Keep AUTOINCREMENT counting from where the old table was, so ids of deleted rows aren't reused. */
    private static function carrySequence(PDO $pdo, string $from, string $to): void
    {
        $st = $pdo->prepare('SELECT seq FROM sqlite_sequence WHERE name = :n');
        $st->execute([':n' => $from]);
        $seq = $st->fetchColumn();
        if ($seq === false) {
            return;
        }
        $up = $pdo->prepare('UPDATE sqlite_sequence SET seq = MAX(seq, :s) WHERE name = :n');
        $up->execute([':s' => (int)$seq, ':n' => $to]);
        if ($up->rowCount() === 0) { // the new table is empty, so it has no counter yet
            $pdo->prepare('INSERT INTO sqlite_sequence (name, seq) VALUES (:n, :s)')->execute([':n' => $to, ':s' => (int)$seq]);
        }
        $pdo->prepare('DELETE FROM sqlite_sequence WHERE name = :n')->execute([':n' => $from]);
    }

    private static function tableExists(PDO $pdo, string $name): bool
    {
        $st = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :n");
        $st->execute([':n' => $name]);
        return (bool)$st->fetchColumn();
    }

    private static function columnNotNull(PDO $pdo, string $table, string $column): bool
    {
        foreach ($pdo->query('PRAGMA table_info(' . $table . ')') as $col) {
            if ($col['name'] === $column) {
                return (int)$col['notnull'] === 1;
            }
        }
        return false;
    }

    private static function columnExists(PDO $pdo, string $table, string $column): bool
    {
        foreach ($pdo->query('PRAGMA table_info(' . $table . ')') as $col) {
            if ($col['name'] === $column) {
                return true;
            }
        }
        return false;
    }
}
