<?php
/** Shared include for every endpoint (and index.php). Outputs nothing on its own. */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// Checked before anything else loads, so older PHP gets a clear message instead of a parse error.
if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Thing Collector needs PHP 8.1 or newer. This server runs PHP ' . PHP_VERSION
        . '. Most hosts let you pick a newer version in their control panel.' . "\n";
    exit;
}

/**
 * Settings come from the first of these that exists:
 *   1. config.php in the app folder (simplest for self-hosting and local testing)
 *   2. thingcollector.config.php in the folder above the app (outside the web root
 *      when the app sits at public_html, and untouched when the app folder is redeployed)
 */
(function () {
    $app = dirname(__DIR__);
    foreach ([$app . '/config.php', dirname($app) . '/thingcollector.config.php'] as $file) {
        if (is_file($file)) {
            require_once $file;
            return;
        }
    }
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Thing Collector isn't configured yet. Copy config.sample.php to config.php "
        . "(or to thingcollector.config.php in the folder above the app) and fill it in.\n";
    exit;
})();

// Settings files written for BrickScanner use BRICKSCAN_ names. Accept them as the
// matching TC_ setting, unless the file also sets the TC_ name itself.
foreach (get_defined_constants(true)['user'] ?? [] as $name => $value) {
    if (strncmp($name, 'BRICKSCAN_', 10) === 0 && !defined('TC_' . substr($name, 10))) {
        define('TC_' . substr($name, 10), $value);
    }
}

// App-internal path: never depends on where the settings file lives.
if (!defined('TC_SCHEMA_PATH')) {
    define('TC_SCHEMA_PATH', dirname(__DIR__) . '/data/schema.sql');
}
// Settings added after the first release, so older settings files may not have them.
if (!defined('TC_COOKIE_DOMAIN')) {
    define('TC_COOKIE_DOMAIN', '');
}
if (!defined('TC_KINDS')) {
    define('TC_KINDS', []); // every kind in kinds/
}
if (!defined('TC_OPENLIBRARY_BASE')) {
    define('TC_OPENLIBRARY_BASE', 'https://openlibrary.org');
}
if (!defined('TC_MUSICBRAINZ_BASE')) {
    define('TC_MUSICBRAINZ_BASE', 'https://musicbrainz.org/ws/2');
}
if (!defined('TC_MUSIC_COUNTRY')) {
    define('TC_MUSIC_COUNTRY', '');
}
if (!defined('TC_USER_AGENT')) {
    define('TC_USER_AGENT', 'ThingCollector/0.1 (+https://github.com/redlentil-productions/thingcollector)');
}
if (!defined('TC_LOOKUPS_PER_MINUTE')) {
    define('TC_LOOKUPS_PER_MINUTE', 60);
}
if (!defined('TC_LOOKUPS_PER_DAY')) {
    define('TC_LOOKUPS_PER_DAY', 1000);
}
// Photo reading (LabelReader): off until a key is set.
if (!defined('TC_ANTHROPIC_KEY')) {
    define('TC_ANTHROPIC_KEY', '');
}
if (!defined('TC_ANTHROPIC_BASE')) {
    define('TC_ANTHROPIC_BASE', 'https://api.anthropic.com/v1');
}
if (!defined('TC_PHOTO_MODEL')) {
    define('TC_PHOTO_MODEL', 'claude-opus-5-5');
}
if (!defined('TC_PHOTO_TIMEOUT')) {
    define('TC_PHOTO_TIMEOUT', 60);
}
if (!defined('TC_PHOTO_READS_PER_DAY')) {
    define('TC_PHOTO_READS_PER_DAY', 50);
}
if (!defined('TC_PHOTO_BLOCKS_PER_DAY')) {
    define('TC_PHOTO_BLOCKS_PER_DAY', 3); // blocked photos before photo reading pauses for the day
}
if (!defined('TC_PHOTO_STORAGE_MB')) {
    define('TC_PHOTO_STORAGE_MB', 200); // photos one person may keep on cards; 0 = no cap
}
if (!defined('TC_PHOTO_BILLING')) {
    define('TC_PHOTO_BILLING', false); // false: the site's key is free to everyone, capped per day
}
if (!defined('TC_PHOTO_MARKUP')) {
    define('TC_PHOTO_MARKUP', 0.40);
}
if (!defined('TC_SECRET_KEY')) {
    define('TC_SECRET_KEY', ''); // without it, people can't save their own API keys
}
if (!defined('TC_ADMIN_EMAILS')) {
    define('TC_ADMIN_EMAILS', []);
}
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Capture.php';
require_once __DIR__ . '/../src/HttpClient.php';
require_once __DIR__ . '/../src/LookupLimits.php';
require_once __DIR__ . '/../src/RebrickableClient.php';
require_once __DIR__ . '/../src/UpcClient.php';
require_once __DIR__ . '/../src/Isbn.php';
require_once __DIR__ . '/../src/OpenLibraryClient.php';
require_once __DIR__ . '/../src/MusicBrainzClient.php';
require_once __DIR__ . '/../src/Kinds.php';
require_once __DIR__ . '/../src/LabelReader.php';
require_once __DIR__ . '/../src/Swatch.php';
require_once __DIR__ . '/../src/Secrets.php';
require_once __DIR__ . '/../src/PhotoBilling.php';
require_once __DIR__ . '/../src/Photos.php';
require_once __DIR__ . '/../src/Sources/LookupSource.php';
require_once __DIR__ . '/../src/Sources/LegoSource.php';
require_once __DIR__ . '/../src/Sources/NoSource.php';
require_once __DIR__ . '/../src/Sources/BookSource.php';
require_once __DIR__ . '/../src/Sources/MusicSource.php';
require_once __DIR__ . '/../src/InventoryRepository.php';
require_once __DIR__ . '/../src/GoogleIdToken.php';
require_once __DIR__ . '/../src/Accounts.php';
require_once __DIR__ . '/../src/Locations.php';

/** The one exit point for JSON. The content-type header is set here and only here. */
function tc_respond(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function tc_fail(string $message, int $status, ?Throwable $e = null, array $extra = []): void
{
    $out = ['ok' => false, 'error' => $message] + $extra;
    if ($e !== null) {
        error_log('[ThingCollector] ' . get_class($e) . ': ' . $e->getMessage());
        if (TC_DEBUG) {
            $out['error_detail'] = $e->getMessage();
        }
    }
    tc_respond($out, $status);
}

function tc_require_method(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
        header('Allow: ' . $method);
        tc_fail('This action needs ' . $method . '.', 405);
    }
}

function tc_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    $d = json_decode($raw, true);
    if (!is_array($d)) {
        tc_fail('Request body must be JSON.', 400);
    }
    return $d;
}

/** A spreadsheet file (UTF-8 with a byte-order mark, so Excel reads names correctly). */
function tc_csv(array $header, array $rows): string
{
    $out = fopen('php://temp', 'w+');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $header, ',', '"', '\\');
    foreach ($rows as $vals) {
        // Keep spreadsheet apps from treating a leading = + - @ as a formula.
        foreach ($vals as &$v) {
            if (is_string($v) && $v !== '' && strpos('=+-@', $v[0]) !== false) {
                $v = "'" . $v;
            }
        }
        unset($v);
        fputcsv($out, $vals, ',', '"', '\\');
    }
    rewind($out);
    $csv = stream_get_contents($out);
    fclose($out);
    return $csv;
}

/** A file name for a collection inside an export ZIP: readable, safe, and unique. */
function tc_zip_name(string $name, int $id, array &$used): string
{
    // Drop only what file systems refuse (/ \ : * ? " < > | and control characters).
    $base = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\/\\\\:*?"<>|\x00-\x1F\x7F]+/u', ' ', $name) ?? ''));
    $base = trim($base, ' .');
    if ($base === '') {
        $base = 'collection ' . $id;
    }
    $n = $base;
    for ($i = 2; isset($used[mb_strtolower($n)]); $i++) {
        $n = $base . ' (' . $i . ')';
    }
    $used[mb_strtolower($n)] = true;
    return $n;
}

/** Positive integer from input, or null. */
function tc_id($v)
{
    if (is_int($v)) {
        return $v > 0 ? $v : null;
    }
    if (is_string($v) && ctype_digit($v) && (int)$v > 0) {
        return (int)$v;
    }
    return null;
}

function tc_text($v, int $max): string
{
    $s = is_string($v) ? trim($v) : '';
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $max, 'UTF-8');
    }
    return substr($s, 0, $max);
}

function tc_strlen(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

/**
 * The signed-in person and their active collection, or null if not signed in.
 * Doesn't check CSRF; use tc_require_auth() in endpoints.
 * @return array|null user_id, email, name, picture, collection_id (null if they have none), role, csrf, token_hash
 */
function tc_load_auth()
{
    $token = isset($_COOKIE[Accounts::COOKIE]) ? (string)$_COOKIE[Accounts::COOKIE] : '';
    $legacy = false;
    if ($token === '' && isset($_COOKIE[Accounts::LEGACY_COOKIE])) {
        $token = (string)$_COOKIE[Accounts::LEGACY_COOKIE];
        $legacy = true;
    }
    if ($token === '') {
        return null;
    }
    $acc = new Accounts(Database::connection());
    $s = $acc->findSession($token);
    if (!$s) {
        return null;
    }
    if ($legacy && !headers_sent()) {
        // Signed in before the cookie was renamed: move the same session to the new name.
        Accounts::setCookie($token, (int)strtotime($s['expires_at']));
        Accounts::setCookie('', 1, Accounts::LEGACY_COOKIE, true);
    }
    $uid = (int)$s['user_id'];
    $cid = $s['collection_id'] !== null ? (int)$s['collection_id'] : null;
    $role = $cid !== null ? $acc->role($uid, $cid) : null;
    if ($role === null) {
        // No longer a member of the remembered collection: fall back to the first one they have.
        $m = $acc->memberships($uid);
        $cid = $m ? $m[0]['id'] : null;
        $role = $m ? $m[0]['role'] : null;
        if ($cid !== null) {
            $acc->setSessionCollection($s['token_hash'], $cid);
        }
    }
    return [
        'user_id' => $uid, 'email' => $s['email'], 'name' => $s['name'], 'picture' => $s['picture'],
        'collection_id' => $cid, 'role' => $role, 'csrf' => $s['csrf_token'], 'token_hash' => $s['token_hash'],
    ];
}

/**
 * Gate for every endpoint that touches a collection: 401 if not signed in,
 * 403 if a write lacks the page's CSRF token or the person has no collection.
 */
function tc_require_auth(bool $needCollection = true): array
{
    $ctx = tc_load_auth();
    if ($ctx === null) {
        tc_fail('Please sign in again.', 401, null, ['signed_in' => false]);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        $sent = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($sent === '' || !hash_equals($ctx['csrf'], $sent)) {
            tc_fail('This page is out of date. Reload it and try again.', 403);
        }
    }
    // A call about one collection names it (?collection_id=), so the page can show several
    // without switching. Without it, the one the session last opened is used.
    $want = $_GET['collection_id'] ?? null;
    if (is_string($want) && $want !== '') {
        $cid = tc_id($want);
        $role = $cid !== null ? (new Accounts(Database::connection()))->role((int)$ctx['user_id'], $cid) : null;
        if ($role === null) {
            tc_fail('You aren\'t a member of that collection.', 403);
        }
        $ctx['collection_id'] = $cid;
        $ctx['role'] = $role;
    }
    if ($needCollection && $ctx['collection_id'] === null) {
        tc_fail('You don\'t have access to a collection any more.', 403);
    }
    LookupLimits::guard(Database::connection(), (int)$ctx['user_id']);
    return $ctx;
}

/** Whether this person can use a location: theirs, or shared with them. */
function tc_can_use_location(array $ctx, int $id): bool
{
    return (new Locations(Database::connection(), (int)$ctx['user_id']))->canSee($id);
}

/** What the page needs to know about the signed-in person. */
function tc_me(array $ctx, Accounts $acc): array
{
    // Every kind's words and fields, so any collection (or a location holding several
    // kinds) can be shown without reloading the page.
    $defs = [];
    foreach (array_keys(Kinds::all()) as $k) {
        $defs[$k] = Kinds::client($k);
    }
    foreach ($acc->memberships($ctx['user_id']) as $c) {
        if (!isset($defs[$c['kind']])) {
            $defs[$c['kind']] = Kinds::client($c['kind']);
        }
    }
    return [
        'user' => ['id' => (int)$ctx['user_id'], 'email' => $ctx['email'], 'name' => $ctx['name'], 'picture' => $ctx['picture']],
        'kind_defs' => (object)$defs,
        // Each drawer with its kind's words, so the drawers screen can say "34 sets".
        'collections' => array_map(function ($c) {
            $w = Kinds::get((string)$c['kind'])['words'];
            return $c + ['one' => $w['one'], 'many' => $w['many']];
        }, $acc->memberships($ctx['user_id'])),
        'collection_id' => $ctx['collection_id'],
        'role' => $ctx['role'],
        // Whether "Read label from photo" works for them now (see PhotoBilling).
        'photo' => (new PhotoBilling(Database::connection(), (int)$ctx['user_id'], (string)$ctx['email']))->availability(),
        // Whether photos read can also be kept on the card (see Photos).
        'keep_photos' => Photos::available(),
        'kind' => $ctx['collection_id'] !== null ? Kinds::client($acc->collectionKind((int)$ctx['collection_id'])) : null,
        'kinds' => array_values(array_map(function ($d) {
            return ['kind' => $d['kind'], 'name' => $d['name'], 'blurb' => $d['blurb'], 'named' => $d['named']];
        }, Kinds::enabled())),
    ];
}

function tc_repo(array $ctx): InventoryRepository
{
    return new InventoryRepository(Database::connection(), (int)$ctx['collection_id']);
}

/** The lookup source for the drawer this repository works on. */
function tc_source(InventoryRepository $repo): LookupSource
{
    return Kinds::source($repo->kind(), $repo);
}
/** One shape for a catalog item, used by every endpoint that returns one. */
function tc_catalog_out(array $row): array
{
    return [
        'id' => (int)$row['id'],
        'kind' => $row['kind'],
        'identifier' => $row['identifier'],
        'display_id' => Kinds::displayId($row['kind'], $row['identifier']),
        'title' => $row['title'],
        'creator' => $row['creator'],
        'year' => $row['year'] !== null ? (int)$row['year'] : null,
        'image_url' => $row['image_url'],
        'barcode' => $row['barcode'],
        'quantity' => (int)$row['quantity'],
        'condition' => $row['condition'],
        'notes' => $row['notes'],
        'location_id' => $row['location_id'] !== null ? (int)$row['location_id'] : null,
        'location' => $row['location'] ?? null,
        'details' => (object)InventoryRepository::details($row['details']),
        'photos' => Photos::forItem(Database::connection(), (int)$row['id']),
        'added_at' => $row['added_at'],
        'updated_at' => $row['updated_at'],
    ];
}

/** One shape for a staged item, used by every endpoint that returns one. */
function tc_staged_out(array $row, InventoryRepository $repo): array
{
    $owned = !empty($row['identifier']) ? $repo->ownedItem($row['identifier']) : null;
    return [
        'item_id' => (int)$row['id'],
        'status' => $row['status'],
        'input_type' => $row['input_type'],
        'source' => $row['source'],
        'raw_value' => $row['raw_value'],
        'item_key' => $row['item_key'],
        'kind' => $row['kind'],
        'identifier' => $row['identifier'],
        'display_id' => Kinds::displayId($row['kind'], $row['identifier']),
        'title' => $row['title'],
        'creator' => $row['creator'],
        'year' => $row['year'] !== null ? (int)$row['year'] : null,
        'image_url' => $row['image_url'],
        'details' => (object)InventoryRepository::details($row['details']),
        'match_source' => $row['match_source'],
        'upc_title' => $row['upc_title'],
        'qty' => (int)$row['qty'],
        'message' => $row['message'],
        'in_inventory' => $owned !== null,
        'owned_qty' => $owned ? (int)$owned['quantity'] : 0,
        'owned_location' => $owned ? $owned['location'] : null,
    ];
}
