<?php
/**
 * Reading labels from photos (src/LabelReader.php). Talks to a stand-in for the Claude API
 * (tests/fixtures/fake_anthropic.php) on a local port, so no key or network is needed.
 *
 *   php tests/photo_test.php
 */

declare(strict_types=1);

$app = dirname(__DIR__);
$port = 8000 + random_int(100, 899);
define('TC_KINDS', []);
define('TC_ANTHROPIC_KEY', 'test-key');
define('TC_ANTHROPIC_BASE', "http://127.0.0.1:$port/v1");
define('TC_PHOTO_MODEL', 'claude-opus-5-5');
define('TC_PHOTO_TIMEOUT', 10);
define('TC_PHOTO_READS_PER_DAY', 2);
define('TC_LOOKUPS_PER_MINUTE', 0);
define('TC_LOOKUPS_PER_DAY', 0);
define('TC_HTTP_CONNECT_TIMEOUT', 5);
define('TC_HTTP_TIMEOUT', 8);
define('TC_USER_AGENT', 'ThingCollector/test');
define('TC_SECRET_KEY', str_repeat('k', 40));
define('TC_ADMIN_EMAILS', ['admin@example.com']);
foreach (['HttpClient', 'LookupLimits', 'Kinds', 'Capture', 'LabelReader', 'Secrets', 'PhotoBilling', 'Swatch'] as $c) {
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
    } catch (UpstreamException $e) {
        return $e->getMessage();
    }
    return '';
}

$paint = Kinds::get('paint');
$jpeg = "\xFF\xD8\xFF\xE0" . str_repeat('x', 100);

echo "Kinds\n";
check($paint['photo_read'] && !Kinds::get('generic')['photo_read'] && !Kinds::get('books')['photo_read'], 'paint reads photos; other kinds don\'t yet');
check(Kinds::client('paint')['photo_read'] === true, 'offered to the page once a key is set');
check(Kinds::client('paint')['photo_first'] === true && Kinds::client('cds')['photo_first'] === false, 'paint leads with the photo; other kinds with the camera');
check(Kinds::problems(['kind' => 'x', 'name' => 'X', 'manual' => true, 'photo_first' => true, 'words' => ['one' => 'x', 'many' => 'xs']])
    === ['photo_first needs photo_read => true'], 'photo_first without photo_read is caught');
check(Kinds::problems(['kind' => 'x', 'name' => 'X', 'source' => 'books', 'photo_read' => true,
    'words' => ['one' => 'x', 'many' => 'xs', 'identifier' => 'ISBN']]) !== [], 'a kind that can\'t be filled in by hand can\'t read photos');

echo "The request\n";
$schema = LabelReader::schema($paint);
$textKeys = array_values(array_diff(array_column($paint['fields'], 'key'), ['swatch']));
check(array_keys($schema['properties']) === ['title', 'creator', 'year', 'code', 'details', 'swatch', 'paper'] && $schema['additionalProperties'] === false,
    'answer has title, creator, year, code, details and where the swatch and paper are, nothing else');
check(array_keys((array)$schema['properties']['details']['properties']) === $textKeys
    && $schema['properties']['details']['required'] === $textKeys, 'details are the kind\'s fields, except the color, which is measured');
check($schema['properties']['swatch']['required'] === ['found', 'x0', 'y0', 'x1', 'y1'] && !isset(LabelReader::schema(Kinds::get('generic'))['properties']['swatch']),
    'only kinds with a color field are asked for a swatch');
check(strpos($schema['properties']['details']['properties']->sheen['description'], 'Eggshell') !== false, 'field hints reach the reader');
check(strpos($schema['properties']['creator']['description'], 'Brand or store. The paint brand') === 0, 'title/creator hints too');
check(LabelReader::mediaType($jpeg) === 'image/jpeg' && LabelReader::mediaType("\x89PNG\r\n\x1A\nxx") === 'image/png'
    && LabelReader::mediaType('RIFF1234WEBPVP8 ') === 'image/webp' && LabelReader::mediaType('GIF89a') === null, 'image types from their first bytes');

echo "Cleaning the answer\n";
$c = LabelReader::clean([
    'title' => '  Custom Color Match 2 ', 'creator' => 'GKM', 'year' => 'not shown', 'code' => '620126013120',
    'details' => ['color_id' => 'CMC26-944557', 'sheen' => 'Eggshell', 'used_in' => '', 'base' => 'B3203', 'nonsense' => 'x'],
], $paint);
check($c['title'] === 'Custom Color Match 2' && $c['year'] === null && $c['code'] === '620126013120', 'trimmed; a year that isn\'t one is dropped');
check($c['details'] === ['color_id' => 'CMC26-944557', 'sheen' => 'Eggshell', 'base' => 'B3203'], 'empty and unknown fields dropped');
check(LabelReader::clean(['title' => str_repeat('a', 500)], $paint)['title'] === str_repeat('a', 200), 'long values capped');

echo "Swatches\n";
// A label photographed in warm light: tan "white" paper, and a brown dab.
$img = imagecreatetruecolor(120, 60);
imagefill($img, 0, 0, imagecolorallocate($img, 196, 176, 150));
imagefilledrectangle($img, 10, 10, 49, 49, imagecolorallocate($img, 98, 60, 36));
imagefilledrectangle($img, 14, 14, 16, 16, imagecolorallocate($img, 0, 0, 0)); // a speck of text at the edge
ob_start();
imagepng($img);
$png = (string)ob_get_clean();
$dab = ['x0' => 8, 'y0' => 8, 'x1' => 52, 'y1' => 52];
$sw = Swatch::fromPhoto($png, $dab, ['x0' => 70, 'y0' => 10, 'x1' => 110, 'y1' => 50]);
check($sw['raw'] === '#623c24', 'the dab\'s color is the middle of the box, ignoring specks and edges');
check($sw['balanced'] && $sw['hex'] === sprintf('#%02x%02x%02x', round(98 * 245 / 196), round(60 * 245 / 176), round(36 * 245 / 150)),
    'corrected so the paper comes out white: the warm cast is gone');
check(Swatch::fromPhoto($png, $dab, null)['hex'] === '#623c24', 'without paper, the color as photographed');
check(Swatch::fromPhoto($png, $dab, ['x0' => 20, 'y0' => 20, 'x1' => 40, 'y1' => 40])['balanced'] === false, '"paper" darker than the dab is ignored');
check(Swatch::fromPhoto($png, ['x0' => 5, 'y0' => 5, 'x1' => 6, 'y1' => 6]) === null && Swatch::fromPhoto('not a photo', $dab) === null,
    'too small a box, or not a photo: no swatch');
check(LabelReader::region(['found' => false, 'x0' => 1, 'y0' => 1, 'x1' => 9, 'y1' => 9]) === null
    && LabelReader::region(['found' => true, 'x0' => 1, 'y0' => 2, 'x1' => 9]) === null, 'boxes that weren\'t found or are incomplete are dropped');

echo "Talking to the API\n";
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$app/tests/fixtures/fake_anthropic.php"],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$reader = new LabelReader();
try {
    $r = $reader->read($jpeg, $paint, 'test-key');
    check($r['title'] === 'Custom Color Match 2' && $r['details']['color_id'] === 'CMC26-944557' && $r['details']['formula'] !== '',
        'a label comes back as card fields');
    check($reader->lastUsage === ['model' => 'claude-opus-5-5', 'usage' => ['input_tokens' => 1600, 'output_tokens' => 220]],
        'what the API reported using is kept, for billing');
    check(!isset($r['details']['swatch']), 'a photo that isn\'t a real image gets no swatch');
    $sent = json_decode((string)file_get_contents(sys_get_temp_dir() . "/tc_fake_anthropic_$port.json"), true);
    $h = $sent['headers'];
    $b = $sent['body'];
    check($h['x-api-key'] === 'test-key' && $h['anthropic-version'] === '2026-10-21' && $h['anthropic-beta'] === 'server-side-fallback-2026-07-01',
        'sends the key, API version and the fallback beta');
    check($b['model'] === 'claude-opus-5-5' && $b['fallbacks'] === 'default' && $b['output_config']['effort'] === 'low' && $b['max_tokens'] === 4000
        && $b['output_config']['format']['type'] === 'json_schema' && !isset($b['thinking']), 'model, fallbacks, low effort, structured output');
    $img = $b['messages'][0]['content'][0];
    check($img['type'] === 'image' && $img['source']['media_type'] === 'image/jpeg' && base64_decode($img['source']['data']) === $jpeg,
        'the photo is sent as a base64 image');
    $r = $reader->read($png, $paint, 'test-key');
    $sent = json_decode((string)file_get_contents(sys_get_temp_dir() . "/tc_fake_anthropic_$port.json"), true);
    check(substr($sent['body']['messages'][0]['content'][1]['text'], -29) === 'The image is 120 x 60 pixels.' && $r['details']['swatch'] === $sw['hex'],
        'the image size is sent, and the swatch is measured where the reader pointed');
    check(strpos(refused(function () use ($reader, $paint) { $reader->read("\xFF\xD8\xFF REFUSE", $paint, 'test-key'); }), 'declined') !== false
        && $reader->lastUsage !== null, 'a refusal says so, and its usage is still recorded');
    check(strpos(refused(function () use ($reader, $paint) { $reader->read("\xFF\xD8\xFF E401", $paint, 'sk-ant-someone'); }), 'your API key') !== false
        && $reader->lastUsage === null, 'someone\'s own bad key sends them to Account; nothing was billed');
    check(strpos(refused(function () use ($reader, $paint) { $reader->read("\xFF\xD8\xFF E529", $paint, 'test-key'); }), 'busy') !== false,
        'overloaded says try again');
    check(strpos(refused(function () use ($reader, $paint) { $reader->read('GIF89a', $paint, 'test-key'); }), 'JPEG') !== false,
        'other files never leave the server');
} finally {
    proc_terminate($server);
    @unlink(sys_get_temp_dir() . "/tc_fake_anthropic_$port.json");
}

echo "Daily cap\n";
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec(file_get_contents("$app/data/schema.sql"));
$now = time();
LookupLimits::spendPhoto($db, 1, $now);
LookupLimits::spendPhoto($db, 1, $now);
check(strpos(refused(function () use ($db, $now) { LookupLimits::spendPhoto($db, 1, $now); }), 'daily limit') !== false, 'the third photo of a 2-a-day cap is refused');
check(refused(function () use ($db, $now) { LookupLimits::spendPhoto($db, 2, $now); }) === '', 'someone else still has theirs');
check(refused(function () use ($db, $now) { LookupLimits::spendPhoto($db, 1, $now + 86400); }) === '', 'and it resets the next day');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
