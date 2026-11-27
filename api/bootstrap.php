<?php
/** Shared include for every endpoint (and index.php). Outputs nothing on its own. */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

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

// App-internal path: never depends on where the settings file lives.
if (!defined('BRICKSCAN_SCHEMA_PATH')) {
    define('BRICKSCAN_SCHEMA_PATH', dirname(__DIR__) . '/data/schema.sql');
}
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Capture.php';
require_once __DIR__ . '/../src/HttpClient.php';
require_once __DIR__ . '/../src/RebrickableClient.php';
require_once __DIR__ . '/../src/UpcClient.php';
require_once __DIR__ . '/../src/Resolver.php';
require_once __DIR__ . '/../src/InventoryRepository.php';
require_once __DIR__ . '/../src/GoogleIdToken.php';
require_once __DIR__ . '/../src/Accounts.php';

/** The one exit point for JSON. The content-type header is set here and only here. */
function brickscan_respond(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function brickscan_fail(string $message, int $status, ?Throwable $e = null, array $extra = []): void
{
    $out = ['ok' => false, 'error' => $message] + $extra;
    if ($e !== null) {
        error_log('[BrickScanner] ' . get_class($e) . ': ' . $e->getMessage());
        if (BRICKSCAN_DEBUG) {
            $out['error_detail'] = $e->getMessage();
        }
    }
    brickscan_respond($out, $status);
}

function brickscan_require_method(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
        header('Allow: ' . $method);
        brickscan_fail('This action needs ' . $method . '.', 405);
    }
}

function brickscan_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    $d = json_decode($raw, true);
    if (!is_array($d)) {
        brickscan_fail('Request body must be JSON.', 400);
    }
    return $d;
}

/** Positive integer from input, or null. */
function brickscan_id($v)
{
    if (is_int($v)) {
        return $v > 0 ? $v : null;
    }
    if (is_string($v) && ctype_digit($v) && (int)$v > 0) {
        return (int)$v;
    }
    return null;
}

function brickscan_text($v, int $max): string
{
    $s = is_string($v) ? trim($v) : '';
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $max, 'UTF-8');
    }
    return substr($s, 0, $max);
}

function brickscan_strlen(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

/**
 * The signed-in person and their active collection, or null if not signed in.
 * Doesn't check CSRF; use brickscan_require_auth() in endpoints.
 * @return array|null user_id, email, name, picture, collection_id (null if they have none), role, csrf, token_hash
 */
function brickscan_load_auth()
{
    $token = isset($_COOKIE[Accounts::COOKIE]) ? (string)$_COOKIE[Accounts::COOKIE] : '';
    if ($token === '') {
        return null;
    }
    $acc = new Accounts(Database::connection());
    $s = $acc->findSession($token);
    if (!$s) {
        return null;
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
function brickscan_require_auth(bool $needCollection = true): array
{
    $ctx = brickscan_load_auth();
    if ($ctx === null) {
        brickscan_fail('Please sign in again.', 401, null, ['signed_in' => false]);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        $sent = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($sent === '' || !hash_equals($ctx['csrf'], $sent)) {
            brickscan_fail('This page is out of date. Reload it and try again.', 403);
        }
    }
    if ($needCollection && $ctx['collection_id'] === null) {
        brickscan_fail('You don\'t have access to a collection any more.', 403);
    }
    return $ctx;
}

/** What the page needs to know about the signed-in person. */
function brickscan_me(array $ctx, Accounts $acc): array
{
    return [
        'user' => ['email' => $ctx['email'], 'name' => $ctx['name'], 'picture' => $ctx['picture']],
        'collections' => $acc->memberships($ctx['user_id']),
        'collection_id' => $ctx['collection_id'],
        'role' => $ctx['role'],
    ];
}

function brickscan_repo(array $ctx): InventoryRepository
{
    return new InventoryRepository(Database::connection(), (int)$ctx['collection_id']);
}

function brickscan_resolver(InventoryRepository $repo): Resolver
{
    return new Resolver($repo, new RebrickableClient(), new UpcClient());
}

/** One shape for a staged item, used by every endpoint that returns one. */
function brickscan_item_out(array $row, InventoryRepository $repo): array
{
    $owned = !empty($row['set_num']) ? $repo->ownedSet($row['set_num']) : null;
    return [
        'item_id' => (int)$row['id'],
        'status' => $row['status'],
        'kind' => $row['kind'],
        'source' => $row['source'],
        'raw_value' => $row['raw_value'],
        'item_key' => $row['item_key'],
        'set_num' => $row['set_num'],
        'display_num' => $row['set_num'] ? Capture::displayNumber($row['set_num']) : null,
        'name' => $row['name'],
        'year' => $row['year'] !== null ? (int)$row['year'] : null,
        'theme' => $row['theme'],
        'subtheme' => $row['subtheme'],
        'num_parts' => $row['num_parts'] !== null ? (int)$row['num_parts'] : null,
        'image_url' => $row['image_url'],
        'match_source' => $row['match_source'],
        'upc_title' => $row['upc_title'],
        'qty' => (int)$row['qty'],
        'message' => $row['message'],
        'in_inventory' => $owned !== null,
        'owned_qty' => $owned ? (int)$owned['quantity'] : 0,
        'owned_location' => $owned ? $owned['location'] : null,
    ];
}
