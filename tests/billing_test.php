<?php
/**
 * Paying for photos (src/PhotoBilling.php) and storing people's own keys (src/Secrets.php),
 * on a site that charges for photos on its key (TC_PHOTO_BILLING on). No network.
 *
 *   php tests/billing_test.php
 */

declare(strict_types=1);

$app = dirname(__DIR__);
define('TC_KINDS', []);
define('TC_ANTHROPIC_KEY', 'sk-ant-site-key');
define('TC_PHOTO_BILLING', true);
define('TC_PHOTO_MARKUP', 0.40);
define('TC_PHOTO_MODEL', 'claude-opus-5-5');
define('TC_SECRET_KEY', str_repeat('s', 64));
define('TC_ADMIN_EMAILS', ['Admin@Example.com']);
foreach (['HttpClient', 'Kinds', 'Capture', 'LabelReader', 'Secrets', 'PhotoBilling', 'LookupLimits'] as $c) {
    require_once "$app/src/$c.php";
}

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    if (!$ok) {
        $failures++;
    }
}
function refused(callable $f): string
{
    try {
        $f();
    } catch (UpstreamException | InvalidArgumentException $e) {
        return $e->getMessage();
    }
    return '';
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec(file_get_contents("$app/data/schema.sql"));
$db->exec('PRAGMA foreign_keys = ON');
$db->exec("INSERT INTO users (id, google_sub, email) VALUES (1, 'a', 'maya@example.com'), (2, 'b', 'theo@example.com'), (3, 'c', 'admin@example.com');
           INSERT INTO collections (id, name, kind) VALUES (7, 'Paint', 'paint');");
$maya = new PhotoBilling($db, 1, 'maya@example.com');
$theo = new PhotoBilling($db, 2, 'theo@example.com');
$admin = new PhotoBilling($db, 3, 'admin@example.com');
$usage = ['model' => 'claude-opus-5-5', 'usage' => ['input_tokens' => 2500, 'output_tokens' => 600]];

echo "Prices\n";
check(PhotoBilling::apiCost($usage) === 22000, '2,500 in + 600 out on Opus 5.5 cost 2.2¢ (in micro-dollars)');
check(PhotoBilling::withMarkup(22000) === 30800, 'plus 40% is 3.08¢');
check(PhotoBilling::apiCost(['model' => 'claude-opus-5-5', 'usage' => ['input_tokens' => 2500, 'output_tokens' => 0, 'iterations' => [
        ['type' => 'message', 'model' => 'claude-opus-5-5', 'input_tokens' => 2500, 'output_tokens' => 0],
        ['type' => 'fallback_message', 'model' => 'claude-opus-4-8', 'input_tokens' => 2500, 'output_tokens' => 600],
    ]]]) === 10000 + 12500 + 15000, 'a fallback attempt is priced at its own model\'s rates');
check(PhotoBilling::price('claude-nobody-1') === [10.0, 50.0], 'a model with no price is charged as the dearest listed');
check(PhotoBilling::reserve() === (int)ceil((5000 * 4 + 4000 * 20) * 1.4), 'a photo holds the most it could cost: 14¢');
check(PhotoBilling::reserve(4, true) === (int)ceil((4 * 5000 * 4 + 8000 * 20) * 1.4), 'four photos identified hold four photos\' input and the longer answer: 34¢');

echo "Own keys\n";
$enc = Secrets::encrypt('sk-ant-api03-secret', 1);
check(strpos($enc, 'secret') === false && Secrets::decrypt($enc, 1) === 'sk-ant-api03-secret', 'stored encrypted, read back');
check(Secrets::decrypt($enc, 2) === null, 'can\'t be moved to someone else\'s account');
check(Secrets::decrypt('v1.' . base64_encode(str_repeat('x', 40)), 1) === null, 'tampered values don\'t read');
check(PhotoBilling::plausibleKey('sk-ant-api03-' . str_repeat('A', 40)) && !PhotoBilling::plausibleKey('sk-ant-short')
    && !PhotoBilling::plausibleKey('hello sk-ant-api03-' . str_repeat('A', 40)), 'only key-shaped text is checked with Anthropic');
check(PhotoBilling::hint('sk-ant-api03-abcdefgh1234') === 'sk-ant-…1234', 'only the last four characters are shown');

echo "Who pays\n";
check(strpos(refused(function () use ($maya) { $maya->payer(); }), 'Not enough photo credit') === 0, 'no key and no credit: told to add either');
check($maya->availability() === ['available' => false, 'via' => null, 'reason' => 'Not enough photo credit. Add credit, or your own API key, in Account.', 'offered' => true],
    'the button explains why instead');
check($admin->payer()['mode'] === 'site' && $admin->isAdmin(), 'admins read on the site\'s key free (email matched without case)');
$maya->saveKey('sk-ant-api03-mayas-own-key-0000');
check($maya->payer() === ['mode' => 'own_key', 'key' => 'sk-ant-api03-mayas-own-key-0000'] && $maya->keyHint() === 'sk-ant-…0000', 'her own key comes first');
check(strpos((string)$db->query('SELECT key_enc FROM user_api_keys')->fetchColumn(), 'mayas') === false, 'and isn\'t in the database in the clear');
$maya->removeKey();
check($maya->keyHint() === null && strpos(refused(function () use ($maya) { $maya->payer(); }), 'Not enough') === 0, 'removed');

echo "Credit\n";
check(strpos(refused(function () use ($db) { PhotoBilling::grant($db, 3, 'nobody@example.com', 1000000, ''); }), 'Nobody') === 0, 'credit only for people who have signed in');
check(strpos(refused(function () use ($db) { PhotoBilling::grant($db, 3, 'maya@example.com', 0, ''); }), 'Enter an amount') === 0, 'not zero');
PhotoBilling::grant($db, 3, 'MAYA@example.com', 10 * PhotoBilling::MICROS, 'Welcome');
check($maya->balance() === 10000000 && $maya->payer()['mode'] === 'credit' && $maya->payer()['key'] === 'sk-ant-site-key', '$10 added: photos now paid from credit on the site\'s key');

$h = $maya->hold('credit', 7);
check($maya->balance() === 10000000 - PhotoBilling::reserve(), 'reading holds 14¢');
$charged = $maya->settle($h, $usage, true);
check($charged === 30800 && $maya->balance() === 10000000 - 30800, 'then settles to the real cost: 3.08¢');

$h = $maya->hold('credit', 7);
check($maya->settle($h, $usage, false) === 0 && $maya->balance() === 10000000 - 30800, 'a photo that couldn\'t be read is free');
$h = $maya->hold('credit', 7);
check($maya->settle($h, null, false) === 0 && (int)$db->query("SELECT COUNT(*) FROM credit_ledger WHERE status = 'hold'")->fetchColumn() === 0,
    'one the API never answered leaves no row');

$hist = $maya->history();
check(count($hist) === 3 && $hist[0]['note'] === 'Couldn\'t be read: not charged' && (int)$hist[0]['api_cost_micros'] === 22000
    && $hist[1]['collection'] === 'Paint' && (int)$hist[1]['amount_micros'] === -30800 && $hist[2]['entry'] === 'grant', 'history: newest first, with costs');

PhotoBilling::grant($db, 3, 'theo@example.com', 200000, ''); // 20¢: one hold fits, two don't
$h1 = $theo->hold('credit', 7);
check(strpos(refused(function () use ($theo) { $theo->hold('credit', 7); }), 'Not enough') === 0, 'two photos at once can\'t overspend');
$theo->settle($h1, $usage, true);
check($theo->balance() === 200000 - 30800 && $theo->payer()['mode'] === 'credit', 'after the first settles, the second can go');

$a = $admin->hold('site', 7);
$admin->settle($a, $usage, true);
check($admin->balance() === 0 && (int)$db->query("SELECT api_cost_micros FROM credit_ledger WHERE id = $a")->fetchColumn() === 22000,
    'free reads cost the person nothing but are still logged with their API cost');

echo "Deleting an account\n";
$maya->saveKey('sk-ant-api03-mayas-own-key-0000');
$db->exec('DELETE FROM users WHERE id = 1');
check((int)$db->query('SELECT COUNT(*) FROM user_api_keys WHERE user_id = 1')->fetchColumn() === 0
    && (int)$db->query('SELECT COUNT(*) FROM credit_ledger WHERE user_id = 1')->fetchColumn() === 0, 'takes their key and history with it');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
