<?php

final class Database
{
    /** Bump when the schema changes, and add a migrateToVn() step. */
    const SCHEMA_VERSION = 2;

    /** @var PDO|null */
    private static $pdo = null;

    public static function connection(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $dir = dirname(BRICKSCAN_DB_PATH);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $pdo = new PDO('sqlite:' . BRICKSCAN_DB_PATH);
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
        // Version 1 never set user_version; recognise it by a sets table without collection_id.
        if ($version === 0 && self::tableExists($pdo, 'sets') && !self::columnExists($pdo, 'sets', 'collection_id')) {
            self::migrateToV2($pdo);
        }
        $sql = file_get_contents(BRICKSCAN_SCHEMA_PATH);
        if ($sql === false) {
            throw new RuntimeException('Schema file is missing.');
        }
        $pdo->exec($sql);
        $pdo->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
    }

    /**
     * Version 1 had one shared inventory. Move it into collection 1 ("Household"),
     * which the first address in BRICKSCAN_ALLOWED_EMAILS claims on first sign-in.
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

    private static function tableExists(PDO $pdo, string $name): bool
    {
        $st = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :n");
        $st->execute([':n' => $name]);
        return (bool)$st->fetchColumn();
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
