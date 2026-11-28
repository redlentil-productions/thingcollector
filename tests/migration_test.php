<?php
/**
 * Upgrade test: builds a version 2 database full of sample data, lets the app
 * upgrade it, and checks every row came through. Also checks a fresh install
 * and that re-opening an upgraded database changes nothing.
 *
 *   php tests/migration_test.php                 # sample data
 *   php tests/migration_test.php path/to/v2.db   # also upgrade a COPY of a real database
 *
 * Works in a temporary folder; never touches the app's own database.
 */

declare(strict_types=1);

$app = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/tc-migration-' . getmypid() . '-' . bin2hex(random_bytes(3));
mkdir($tmp);
register_shutdown_function(function () use ($tmp) {
    foreach (glob($tmp . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmp);
});

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    if (!$ok) {
        $failures++;
    }
}

/** Runs one upgrade in a child process (Database keeps one connection per process). */
function openWithApp(string $dbPath): string
{
    $script = sprintf(
        '<?php define("TC_DB_PATH", %s); define("TC_SCHEMA_PATH", %s); define("TC_MISS_TTL_DAYS", 7);'
        . ' require %s; Database::connection(); echo "opened";',
        var_export($dbPath, true),
        var_export(dirname(__DIR__) . '/data/schema.sql', true),
        var_export(dirname(__DIR__) . '/src/Database.php', true)
    );
    $file = dirname($dbPath) . '/open.php';
    file_put_contents($file, $script);
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1');
    unlink($file);
    return (string)$out;
}

function db(string $path): PDO
{
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $pdo;
}

function one(PDO $pdo, string $sql, array $p = [])
{
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetch();
}

function val(PDO $pdo, string $sql, array $p = [])
{
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
}

function tables(PDO $pdo): array
{
    return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
        ->fetchAll(PDO::FETCH_COLUMN);
}

// ---------------------------------------------------------------- 1. sample v2 database
echo "Upgrading a sample version 2 database\n";
$path = $tmp . '/bricks.db';
$v2 = db($path);
$v2->exec(file_get_contents($app . '/tests/fixtures/schema-v2.sql'));
$v2->exec('PRAGMA user_version = 2');
$v2->exec(<<<'SQL'
INSERT INTO collections (id, name) VALUES (1, 'Household'), (2, 'Office'), (3, 'Attic'), (4, 'Unclaimed');
INSERT INTO users (id, google_sub, email, name) VALUES (1, 'g1', 'a@example.com', 'A'), (2, 'g2', 'b@example.com', 'B');
INSERT INTO collection_members (collection_id, email, user_id, role) VALUES (1, 'a@example.com', 1, 'owner'),
    (2, 'b@example.com', 2, 'owner'), (1, 'b@example.com', 2, 'member'), (1, 'pending@example.com', NULL, 'member'),
    (3, 'a@example.com', 1, 'owner');
INSERT INTO auth_sessions (token_hash, user_id, collection_id, csrf_token, expires_at)
    VALUES ('h1', 1, 1, 'c1', '2099-01-01T00:00:00.000Z');
INSERT INTO locations (id, collection_id, name, note) VALUES (3, 1, 'Shelf', 'top'), (4, 2, 'Desk', NULL),
    (7, 3, 'shelf', 'dupe'), (8, 3, 'Attic box', NULL), (9, 4, 'Garage', NULL);
INSERT INTO capture_sessions (id, collection_id, status, location_id) VALUES (10, 1, 'committed', 3), (11, 1, 'open', NULL), (12, 2, 'open', 4),
    (13, 3, 'committed', 7);
INSERT INTO sets (id, collection_id, set_num, name, year, theme, subtheme, num_parts, image_url, barcode, quantity, condition,
                  notes, location_id, session_id, added_at, updated_at) VALUES
    (5, 1, '75347-1', 'TIE Bomber', 2023, 'Star Wars', NULL, 625, 'https://img/1.jpg', '0673419375347', 2, 'sealed',
        'gift', 3, 10, '2026-01-01T00:00:00.000Z', '2026-01-02T00:00:00.000Z'),
    (6, 1, '6876-1', 'Alpha Centauri Outpost', 1986, 'Space', 'Classic Space', NULL, NULL, NULL, 1, '', NULL, NULL, NULL,
        '2026-01-03T00:00:00.000Z', '2026-01-03T00:00:00.000Z'),
    (9, 2, '75347-1', 'TIE Bomber', 2023, 'Star Wars', NULL, 625, NULL, NULL, 1, 'built', 'It''s "quoted"', 4, NULL,
        '2026-01-04T00:00:00.000Z', '2026-01-04T00:00:00.000Z'),
    (11, 3, '10497-1', 'Galaxy Explorer', 2022, 'Icons', NULL, 1254, NULL, NULL, 1, '', NULL, 7, 13,
        '2026-01-05T00:00:00.000Z', '2026-01-05T00:00:00.000Z');
INSERT INTO capture_items (id, session_id, raw_value, kind, item_key, source, status, set_num, match_source, name, year,
                           theme, subtheme, num_parts, image_url, upc_title, qty, message) VALUES
    (20, 11, '673419375347', 'barcode', '0673419375347', 'scan', 'found', '75347-1', 'barcode_map', 'TIE Bomber', 2023,
        'Star Wars', NULL, 625, NULL, NULL, 0, NULL),
    (21, 11, '6876', 'set', '6876-1', 'typed', 'found', '6876-1', 'set_number', 'Alpha Centauri Outpost', 1986,
        'Space', 'Classic Space', NULL, NULL, NULL, 1, NULL),
    (22, 11, '5702017583488', 'barcode', '5702017583488', 'scan', 'not_found', NULL, NULL, NULL, NULL,
        NULL, NULL, NULL, NULL, 'LEGO thing', 1, 'Found a listing but no set number in it.'),
    (23, 11, 'abc', 'barcode', 'abc', 'scan', 'not_found', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'Couldn''t read that'),
    (24, 12, '99999', 'set', '99999-1', 'typed', 'error', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 'Timed out');
INSERT INTO set_cache (set_num, found, name, year, theme, subtheme, num_parts, image_url, raw_json, cached_at) VALUES
    ('75347-1', 1, 'TIE Bomber', 2023, 'Star Wars', NULL, 625, 'https://img/1.jpg', '{"set_num":"75347-1"}', '2026-01-01T00:00:00.000Z'),
    ('1-1', 0, NULL, NULL, NULL, NULL, NULL, NULL, '{"detail":"Not found."}', '2026-01-05T00:00:00.000Z');
INSERT INTO upc_cache (gtin, found, titles, raw_json) VALUES ('0673419375347', 1, '{"titles":["LEGO 75347"],"models":[]}', '{}');
INSERT INTO barcode_map (gtin, set_num, source) VALUES ('0673419375347', '75347-1', 'upcitemdb'), ('5702017583488', '6876-1', 'user');
INSERT INTO themes (id, name, parent_id) VALUES (158, 'Star Wars', NULL), (130, 'Classic Space', 126);
INSERT INTO kv_cache (key, value, expires_at) VALUES ('google_certs', '{}', 9999999999);
UPDATE sqlite_sequence SET seq = 50 WHERE name = 'sets';          -- sets 7..50 were deleted
UPDATE sqlite_sequence SET seq = 80 WHERE name = 'capture_items';
SQL);
$before = [];
foreach (['collections', 'users', 'collection_members', 'auth_sessions', 'kv_cache', 'upc_cache'] as $t) {
    $before[$t] = $v2->query("SELECT * FROM $t ORDER BY 1")->fetchAll();
}
$v2 = null;

$out = openWithApp($path);
check($out === 'opened', 'the app opens the database and upgrades it' . ($out === 'opened' ? '' : ": $out"));

$db = db($path);
check((int)val($db, 'PRAGMA user_version') === 5, 'schema version is 5');
$sub = array_values(array_filter($db->query('PRAGMA table_info(users)')->fetchAll(), function ($c) { return $c['name'] === 'google_sub'; }))[0];
check((int)$sub['notnull'] === 0, 'users.google_sub may be empty (email-only accounts)');
$db->exec("INSERT INTO users (google_sub, email) VALUES (NULL, 'e1@example.com'), (NULL, 'e2@example.com')");
check((int)val($db, "SELECT COUNT(*) FROM users WHERE google_sub IS NULL") === 2, 'several email-only accounts');
$dupe = true;
try {
    $db->exec("INSERT INTO users (google_sub, email) VALUES ('g1', 'x@example.com')");
    $dupe = false;
} catch (PDOException $e) {
}
check($dupe, 'a Google id still belongs to one account');
check(in_array('login_links', tables($db), true) && !in_array('users_v5', tables($db), true), 'login_links exists; no leftover users_v5');
check((int)val($db, "SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'idx_users_email'") === 1, 'the users email index is back');
$db->exec("DELETE FROM users WHERE email IN ('e1@example.com', 'e2@example.com')");
$t = tables($db);
foreach (['items', 'lookup_cache', 'lego_themes', 'barcode_map', 'capture_items'] as $want) {
    check(in_array($want, $t, true), "table $want exists");
}
foreach (['sets', 'set_cache', 'themes', 'capture_items_v3', 'barcode_map_v3'] as $gone) {
    check(!in_array($gone, $t, true), "old table $gone is gone");
}
check(count(glob($tmp . '/bricks.v2-backup-*.db') ?: []) === 1, 'a backup copy was written next to the database');
$backup = (glob($tmp . '/bricks.v2-backup-*.db') ?: [''])[0];
if ($backup !== '') {
    $b = db($backup);
    check((int)val($b, 'SELECT COUNT(*) FROM sets') === 4 && (int)val($b, 'PRAGMA user_version') === 2,
        'the backup is the untouched version 2 database');
    $b = null;
}

foreach ($before as $table => $rows) {
    $now = $db->query("SELECT * FROM $table ORDER BY 1")->fetchAll();
    if ($table === 'collections') {
        foreach ($now as &$r) {
            check($r['kind'] === 'lego', "collection {$r['id']} is kind lego");
            unset($r['kind']);
        }
        unset($r);
    }
    check($now === $rows, "$table is unchanged");
}

check((int)val($db, 'SELECT COUNT(*) FROM items') === 4, 'four items');

$locs = $db->query('SELECT id, owner_user_id, collection_id, name, note FROM locations ORDER BY id')->fetchAll();
check($locs === [
    ['id' => 3, 'owner_user_id' => 1, 'collection_id' => null, 'name' => 'Shelf', 'note' => 'top'],
    ['id' => 4, 'owner_user_id' => 2, 'collection_id' => null, 'name' => 'Desk', 'note' => null],
    ['id' => 8, 'owner_user_id' => 1, 'collection_id' => null, 'name' => 'Attic box', 'note' => null],
    ['id' => 9, 'owner_user_id' => null, 'collection_id' => 4, 'name' => 'Garage', 'note' => null],
], 'locations move to their owner; same-named ones merge; an unowned collection keeps its own');
check((int)val($db, 'SELECT location_id FROM items WHERE id = 11') === 3 && (int)val($db, 'SELECT location_id FROM capture_sessions WHERE id = 13') === 3,
    'a card and a batch in the merged location now point at the one kept');
check((int)val($db, "SELECT seq FROM sqlite_sequence WHERE name = 'locations'") >= 9, 'location ids keep counting');
$dupe = true;
try {
    $db->exec("INSERT INTO locations (owner_user_id, name) VALUES (1, 'SHELF')");
    $dupe = false;
} catch (PDOException $e) {
}
check($dupe, 'one owner can\'t have two locations with the same name');
$i = one($db, 'SELECT * FROM items WHERE id = 5');
check($i['collection_id'] == 1 && $i['kind'] === 'lego' && $i['identifier'] === '75347-1' && $i['title'] === 'TIE Bomber'
    && $i['creator'] === null && (int)$i['year'] === 2023 && $i['image_url'] === 'https://img/1.jpg'
    && $i['barcode'] === '0673419375347' && (int)$i['quantity'] === 2 && $i['condition'] === 'sealed' && $i['notes'] === 'gift'
    && (int)$i['location_id'] === 3 && (int)$i['session_id'] === 10
    && $i['added_at'] === '2026-01-01T00:00:00.000Z' && $i['updated_at'] === '2026-01-02T00:00:00.000Z',
    'item 5 keeps its id and every field');
check(json_decode($i['details'], true) === ['theme' => 'Star Wars', 'subtheme' => null, 'num_parts' => 625], 'item 5 details hold theme and pieces');
$i = one($db, 'SELECT * FROM items WHERE id = 6');
check(json_decode($i['details'], true) === ['theme' => 'Space', 'subtheme' => 'Classic Space', 'num_parts' => null]
    && $i['location_id'] === null && $i['barcode'] === null, 'item 6 with empty fields');
$i = one($db, 'SELECT * FROM items WHERE id = 9');
check($i['collection_id'] == 2 && $i['notes'] === 'It\'s "quoted"' && $i['condition'] === 'built', 'item 9 in the second collection');
check(val($db, "SELECT COUNT(*) FROM items WHERE json_extract(details, '$.theme') = 'Star Wars'") == 2, 'theme is searchable');

$dupe = true;
try {
    $db->exec("INSERT INTO items (collection_id, kind, identifier, title) VALUES (1, 'lego', '75347-1', 'x')");
    $dupe = false;
} catch (PDOException $e) {
}
check($dupe, 'the same identifier twice in one collection is refused');
$db->exec("INSERT INTO items (collection_id, kind, identifier, title) VALUES (1, 'generic', NULL, 'a'), (1, 'generic', NULL, 'b')");
check(true, 'several hand-entered items without an identifier are allowed');
check((int)val($db, "SELECT MIN(id) FROM items WHERE kind = 'generic'") === 51, 'new items continue after the highest id ever used');
check((int)val($db, "SELECT seq FROM sqlite_sequence WHERE name = 'capture_items'") === 80
    && val($db, "SELECT COUNT(*) FROM sqlite_sequence WHERE name IN ('sets', 'capture_items_v3')") == 0, 'staging ids continue too');
$db->exec("DELETE FROM items WHERE kind = 'generic'");

check((int)val($db, 'SELECT COUNT(*) FROM capture_items') === 5, 'five staged items');
$c = one($db, 'SELECT * FROM capture_items WHERE id = 20');
check($c['input_type'] === 'barcode' && $c['kind'] === 'lego' && $c['identifier'] === '75347-1' && $c['title'] === 'TIE Bomber'
    && $c['match_source'] === 'barcode_map' && (int)$c['qty'] === 0 && $c['status'] === 'found'
    && json_decode($c['details'], true)['num_parts'] === 625, 'staged barcode item');
$c = one($db, 'SELECT * FROM capture_items WHERE id = 21');
check($c['input_type'] === 'identifier' && $c['match_source'] === 'identifier' && $c['item_key'] === '6876-1', 'staged typed set number');
$c = one($db, 'SELECT * FROM capture_items WHERE id = 22');
check($c['identifier'] === null && $c['details'] === '{}' && $c['upc_title'] === 'LEGO thing' && $c['status'] === 'not_found', 'staged not-found item');
$c = one($db, 'SELECT * FROM capture_items WHERE id = 24');
check($c['status'] === 'error' && $c['message'] === 'Timed out' && (int)$c['session_id'] === 12, 'staged failed lookup');

$l = one($db, "SELECT * FROM lookup_cache WHERE kind = 'lego' AND key = '75347-1'");
$d = json_decode((string)$l['data_json'], true);
check((int)$l['found'] === 1 && $d['identifier'] === '75347-1' && $d['title'] === 'TIE Bomber' && $d['year'] === 2023
    && $d['details']['theme'] === 'Star Wars' && $l['raw_json'] === '{"set_num":"75347-1"}'
    && $l['cached_at'] === '2026-01-01T00:00:00.000Z', 'cached set details');
$l = one($db, "SELECT * FROM lookup_cache WHERE kind = 'lego' AND key = '1-1'");
check((int)$l['found'] === 0 && $l['data_json'] === null && $l['cached_at'] === '2026-01-05T00:00:00.000Z', 'cached miss keeps its date');

$m = $db->query('SELECT gtin, kind, identifier, source FROM barcode_map ORDER BY gtin')->fetchAll();
check($m === [
    ['gtin' => '0673419375347', 'kind' => 'lego', 'identifier' => '75347-1', 'source' => 'upcitemdb'],
    ['gtin' => '5702017583488', 'kind' => 'lego', 'identifier' => '6876-1', 'source' => 'user'],
], 'learned barcodes, including your own correction');
check((int)val($db, 'SELECT COUNT(*) FROM lego_themes') === 2, 'LEGO themes');
check($db->query('PRAGMA foreign_key_check')->fetchAll() === [], 'no broken references');
check(val($db, 'PRAGMA integrity_check') === 'ok', 'database integrity check');

$snapshot = [];
foreach (tables($db) as $tb) {
    $snapshot[$tb] = $db->query("SELECT * FROM $tb ORDER BY 1")->fetchAll();
}
$db = null;
$out = openWithApp($path);
$db = db($path);
$same = true;
foreach (tables($db) as $tb) {
    $same = $same && (($snapshot[$tb] ?? null) === $db->query("SELECT * FROM $tb ORDER BY 1")->fetchAll());
}
check($out === 'opened' && $same && count(glob($tmp . '/bricks.v2-backup-*.db') ?: []) === 1,
    'opening it again changes nothing and makes no second backup');
$db = null;

// ---------------------------------------------------------------- 1b. a version 4 database
echo "Upgrading a version 4 database (accounts need a Google id)\n";
$v4path = $tmp . '/v4.db';
$out = openWithApp($v4path); // starts at the current version; rebuild users the version 4 way
$v4 = db($v4path);
$v4->exec('PRAGMA foreign_keys = OFF');
$v4->exec('DROP TABLE users');
$v4->exec('DROP TABLE login_links');
$v4->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, google_sub TEXT NOT NULL UNIQUE,
    email TEXT NOT NULL COLLATE NOCASE, name TEXT, picture TEXT,
    created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ','now')), last_login_at TEXT)");
$v4->exec("INSERT INTO users (id, google_sub, email, name, picture, created_at, last_login_at) VALUES
    (3, 'g3', 'c@example.com', 'C', 'https://pic', '2026-01-01T00:00:00.000Z', '2026-02-01T00:00:00.000Z')");
$v4->exec("UPDATE sqlite_sequence SET seq = 9 WHERE name = 'users'");
$v4->exec("INSERT INTO collections (id, name, kind) VALUES (1, 'Mine', 'books')");
$v4->exec("INSERT INTO collection_members (collection_id, email, user_id, role) VALUES (1, 'c@example.com', 3, 'owner')");
$v4->exec("INSERT INTO auth_sessions (token_hash, user_id, csrf_token, expires_at) VALUES ('h', 3, 'c', '2099-01-01T00:00:00.000Z')");
$v4->exec("INSERT INTO items (collection_id, kind, title) VALUES (1, 'books', 'A book')");
$v4->exec('PRAGMA user_version = 4');
$v4 = null;
$out = openWithApp($v4path);
$db = db($v4path);
check($out === 'opened' && (int)val($db, 'PRAGMA user_version') === 5, 'it upgrades to version 5');
check(one($db, 'SELECT * FROM users') === ['id' => 3, 'google_sub' => 'g3', 'email' => 'c@example.com', 'name' => 'C',
    'picture' => 'https://pic', 'created_at' => '2026-01-01T00:00:00.000Z', 'last_login_at' => '2026-02-01T00:00:00.000Z'],
    'the account keeps its id and every field');
check((int)val($db, 'SELECT COUNT(*) FROM auth_sessions WHERE user_id = 3') === 1 && (int)val($db, 'SELECT COUNT(*) FROM collection_members WHERE user_id = 3') === 1,
    'its sign-in and membership still point at it');
check((int)val($db, "SELECT seq FROM sqlite_sequence WHERE name = 'users'") === 9, 'account ids keep counting');
check(count(glob($tmp . '/v4.v4-backup-*.db') ?: []) === 1, 'a backup was written first');
check($db->query('PRAGMA foreign_key_check')->fetchAll() === [] && val($db, 'PRAGMA integrity_check') === 'ok', 'no broken references, integrity ok');
$db = null;

// ---------------------------------------------------------------- 2. fresh install
echo "Fresh install\n";
$fresh = $tmp . '/fresh.db';
$out = openWithApp($fresh);
$db = db($fresh);
check($out === 'opened' && (int)val($db, 'PRAGMA user_version') === 5, 'a new database starts at version 5');
check(in_array('items', tables($db), true) && !in_array('sets', tables($db), true), 'with items and no sets table');
check(glob($tmp . '/fresh.v*-backup-*.db') === [], 'and no backup, since there was nothing to keep');
$db = null;

// ---------------------------------------------------------------- 3. optional: a copy of a real database
if (isset($argv[1])) {
    echo "Upgrading a copy of {$argv[1]}\n";
    $real = $tmp . '/real.db';
    $src = db($argv[1]);
    $src->exec('VACUUM INTO ' . $src->quote($real));
    $src = null;
    $r = db($real);
    $counts = [];
    foreach (['collections', 'users', 'collection_members', 'capture_sessions', 'capture_items', 'sets',
                 'set_cache', 'upc_cache', 'barcode_map', 'themes'] as $tb) {
        $counts[$tb] = in_array($tb, tables($r), true) ? (int)val($r, "SELECT COUNT(*) FROM $tb") : 0;
    }
    $sumQty = (int)val($r, 'SELECT COALESCE(SUM(quantity), 0) FROM sets');
    $r = null;
    echo '  before: ' . json_encode($counts) . "\n";
    $out = openWithApp($real);
    check($out === 'opened', 'the app upgrades it' . ($out === 'opened' ? '' : ": $out"));
    $r = db($real);
    $map = ['sets' => 'items', 'set_cache' => 'lookup_cache', 'themes' => 'lego_themes'];
    foreach ($counts as $tb => $n) {
        $now = $map[$tb] ?? $tb;
        check((int)val($r, "SELECT COUNT(*) FROM $now") === $n, "$tb: $n rows" . ($now !== $tb ? " (now $now)" : ''));
    }
    check((int)val($r, 'SELECT COALESCE(SUM(quantity), 0) FROM items') === $sumQty, "total copies still $sumQty");
    check($r->query('PRAGMA foreign_key_check')->fetchAll() === [] && val($r, 'PRAGMA integrity_check') === 'ok',
        'no broken references, integrity ok');
    $r = null;
}

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
