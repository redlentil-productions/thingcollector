<?php
/**
 * Sign-in by emailed link: links work once and expire, sending is capped, links never
 * point at a host the request made up, mail headers can't be injected, and Google and
 * email sign-ins with the same address reach the same account.
 *
 *   php tests/email_signin_test.php
 *
 * Uses a database in a temporary folder; never touches the app's own.
 */

declare(strict_types=1);

$app = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/tc-email-' . getmypid() . '-' . bin2hex(random_bytes(3));
mkdir($tmp);
register_shutdown_function(function () use ($tmp) {
    foreach (glob($tmp . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmp);
});

define('TC_DB_PATH', $tmp . '/test.db');
define('TC_SCHEMA_PATH', $app . '/data/schema.sql');
define('TC_ALLOWED_EMAILS', ['owner@example.com']);
define('TC_ALLOW_ANY_GOOGLE_ACCOUNT', false);
define('TC_ALLOW_ANY_EMAIL', false);
define('TC_EMAIL_SIGNIN', true);
define('TC_SITE_URL', 'https://collect.example.com/');
define('TC_COOKIE_DOMAIN', '');
define('TC_MAIL_FROM', 'signin@example.com');
define('TC_MAIL_FROM_NAME', "Thing\r\nBcc: evil@example.net Collector");
define('TC_MAIL_TRANSPORT', 'log');
define('TC_EMAIL_LINK_MINUTES', 15);
define('TC_EMAIL_LINKS_PER_HOUR', 100);
define('TC_SESSION_DAYS', 30);
define('TC_LOOKUPS_PER_MINUTE', 60);
define('TC_LOOKUPS_PER_DAY', 1000);
foreach (['Database', 'HttpClient', 'LookupLimits', 'Mailer', 'EmailLinks', 'Accounts'] as $c) {
    require $app . '/src/' . $c . '.php';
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

$db = Database::connection();
$links = new EmailLinks($db);
$acc = new Accounts($db);
$now = 1_800_000_000;

echo "Links\n";
$t = $links->create('Someone@Example.com', $now);
check((bool)preg_match('/^[0-9a-f]{64}$/', $t), 'a link secret is 64 hex characters');
check((int)$db->query("SELECT COUNT(*) FROM login_links WHERE token_hash = '$t'")->fetchColumn() === 0, 'the secret itself isn\'t stored');
check($links->peek($t, $now + 60) === 'someone@example.com', 'opening the link shows whose it is');
check($links->peek($t, $now + 60) === 'someone@example.com', 'and opening it again still does (a mail scanner doesn\'t use it up)');
check($links->consume($t, $now + 60) === 'someone@example.com', 'the Sign in button uses it');
check($links->consume($t, $now + 61) === null && $links->peek($t, $now + 61) === null, 'it works only once');
$old = $links->create('late@example.com', $now);
check($links->consume($old, $now + 15 * 60 + 1) === null, 'it stops working after 15 minutes');
$a = $links->create('two@example.com', $now);
$b = $links->create('two@example.com', $now + 5);
check($links->consume($b, $now + 10) === 'two@example.com' && $links->consume($a, $now + 11) === null, 'using one link cancels the address\'s other links');
check($links->consume('', $now) === null && $links->consume(str_repeat('z', 64), $now) === null
    && $links->consume(strtoupper($links->create('x@example.com', $now)), $now) === null, 'malformed secrets are refused');

echo "Sending limits\n";
$results = [];
for ($i = 0; $i < 6; $i++) {
    $results[] = $links->spend('busy@example.com', '203.0.113.1', $now);
}
check(array_slice($results, 0, 5) === [null, null, null, null, null] && is_string($results[5]), 'five emails an hour to one address, then a message');
check($links->spend('busy@example.com', '203.0.113.1', $now + 3600) === null, 'the next hour starts again');
$quiet = [];
for ($i = 0; $i < 6; $i++) {
    $quiet[] = $links->spend('stranger@example.com', '203.0.113.2', $now, false);
}
check(is_string($quiet[5]) && $quiet[4] === null, 'an address that gets no email hits the same limit, so the limit gives nothing away');
check((int)$db->query("SELECT value FROM kv_cache WHERE key LIKE 'maillink:s:%' ORDER BY key LIMIT 1")->fetchColumn() === 5,
    'but it doesn\'t use up the site-wide allowance');
$ip = [];
for ($i = 0; $i < 21; $i++) {
    $ip[] = $links->spend("p$i@example.com", '198.51.100.7', $now);
}
check(count(array_filter($ip, 'is_null')) === 20 && is_string($ip[20]), 'twenty an hour from one IP address');
check((int)$db->query("SELECT COUNT(*) FROM kv_cache WHERE key LIKE '%198.51.100.7%' OR key LIKE '%busy@%'")->fetchColumn() === 0,
    'addresses and IPs are stored only hashed');

echo "Where links point\n";
$_SERVER['HTTP_HOST'] = 'evil.example.net';
check(EmailLinks::siteUrl() === 'https://collect.example.com/', 'a made-up Host header doesn\'t change the link');
$_SERVER['HTTP_HOST'] = 'collect.example.com';
check(EmailLinks::siteUrl() === 'https://collect.example.com/', 'the site itself');
check(EmailLinks::configProblem() === null, 'this test\'s settings are complete');
[$subject, $body] = EmailLinks::message('https://collect.example.com/?signin=abc', 'collect.example.com');
check(strpos($body, 'https://collect.example.com/?signin=abc') !== false && strpos($body, '15 minutes') !== false, 'the email has the link and how long it works');

echo "Mail\n";
check(!Mailer::isAddress("a@example.com\r\nBcc: x@example.net") && !Mailer::isAddress('a@example.com, b@example.com')
    && !Mailer::isAddress('<a@example.com>') && Mailer::isAddress('a.b+c@example.co.uk'), 'only plain single addresses are accepted');
$h = implode("\r\n", Mailer::headers('a@example.com', "Hi\r\nBcc: x@example.net", true));
check(!preg_match('/(^|\r\n)Bcc:/i', $h) && substr_count($h, "\n") === substr_count($h, "\r\n"), 'a line break in the name or subject can\'t add a header');
check(strpos($h, "\r\nFrom: Thing Bcc: evil@example.net Collector <signin@example.com>") !== false, 'the From name is flattened to one line');
$log = $tmp . '/php.log';
ini_set('error_log', $log);
Mailer::send('a@example.com', 'Subject', "Body\n");
check(strpos((string)file_get_contents($log), 'email to a@example.com: Subject') !== false, 'the log transport writes the email to the error log');

echo "Who gets a link\n";
check($acc->mayGetEmailLink('Owner@example.com'), 'an address on TC_ALLOWED_EMAILS');
check(!$acc->mayGetEmailLink('stranger@example.com'), 'not a stranger');
$db->exec("INSERT INTO collections (id, name, kind) VALUES (1, 'Books', 'books')");
$db->exec("INSERT INTO collection_members (collection_id, email, role) VALUES (1, 'friend@example.com', 'member')");
check($acc->mayGetEmailLink('friend@example.com'), 'someone a collection is shared with');

echo "One account per address\n";
$e = $acc->upsertEmailUser('Friend@Example.com');
check($e['google_sub'] === null && $e['email'] === 'friend@example.com', 'an email sign-in makes an account with no Google id');
check($acc->mayGetEmailLink('friend@example.com'), 'who can then keep signing in');
$g = $acc->upsertUser(['sub' => 'g-friend', 'email' => 'friend@example.com', 'name' => 'Friend', 'picture' => 'https://pic']);
check((int)$g['id'] === (int)$e['id'] && $g['google_sub'] === 'g-friend' && $g['name'] === 'Friend', 'signing in with Google later reaches the same account');
$again = $acc->upsertEmailUser('friend@example.com');
check((int)$again['id'] === (int)$e['id'] && $again['google_sub'] === 'g-friend' && $again['name'] === 'Friend', 'and an email link after that does too, keeping the Google details');
$g2 = $acc->upsertUser(['sub' => 'g-owner', 'email' => 'owner@example.com', 'name' => 'Owner']);
$e2 = $acc->upsertEmailUser('owner@example.com');
check((int)$g2['id'] === (int)$e2['id'], 'a Google account first, then an email link: one account');
$g3 = $acc->upsertUser(['sub' => 'g-owner', 'email' => 'owner@example.com']);
check($g3['name'] === 'Owner', 'a Google sign-in without a name keeps the one on file');
check((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 2, 'two people, two accounts');

echo "Deleting an account\n";
$links->create('friend@example.com', time());
$acc->deleteAccount((int)$e['id'], 'friend@example.com');
check((int)$db->query("SELECT COUNT(*) FROM login_links WHERE email = 'friend@example.com'")->fetchColumn() === 0, 'its sign-in links go too');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
