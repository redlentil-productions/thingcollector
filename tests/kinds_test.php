<?php
/**
 * Checks every kind definition in kinds/ and how the app reads it.
 *
 *   php tests/kinds_test.php
 */

declare(strict_types=1);

define('TC_KINDS', []);
require dirname(__DIR__) . '/src/Capture.php';
require dirname(__DIR__) . '/src/Kinds.php';
require dirname(__DIR__) . '/src/Sources/LookupSource.php';
require dirname(__DIR__) . '/src/Sources/NoSource.php';
require dirname(__DIR__) . '/src/Isbn.php';

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    if (!$ok) {
        $failures++;
    }
}

echo "Kind definitions\n";
$files = glob(dirname(__DIR__) . '/kinds/*.php') ?: [];
check(count($files) >= 4, count($files) . ' definition files');
foreach ($files as $file) {
    $def = require $file;
    $problems = is_array($def) ? Kinds::problems($def, $file) : ['the file must return an array'];
    check($problems === [], basename($file) . ($problems ? ': ' . implode('; ', $problems) : ' is valid'));
}
check(array_keys(Kinds::all()) === ['books', 'cassettes', 'cds', 'generic', 'lego', 'paint', 'vinyl'], 'all seven kinds load');
check(array_keys(Kinds::enabled()) === ['books', 'cassettes', 'cds', 'lego', 'paint', 'vinyl', 'generic'], 'hand-filled kind last in the New collection menu');
check(Kinds::displayId('cds', 'fb70321f-78df-30ff-92de-21a4bc9ca16c') === null && array_keys(Kinds::fields('cds', 'total')) === ['tracks'],
    'CDs hide the release ID and total their tracks');

echo "Music kinds\n";
foreach (['cds' => 'CD', 'vinyl' => 'Vinyl', 'cassettes' => 'Cassette'] as $k => $fmt) {
    $c = Kinds::client($k);
    check(Kinds::get($k)['music_format'] === $fmt && $c['has_source'] && $c['manual'] && $c['text_search'] && Kinds::displayId($k, 'fb70321f-78df-30ff-92de-21a4bc9ca16c') === null,
        "$k: looked up on MusicBrainz as $fmt, searchable by album, can be added by hand");
}
check(Kinds::get('lego')['music_format'] === null, 'other kinds have no music format');
check(Kinds::problems(['kind' => 'tapes', 'name' => 'T', 'source' => 'music', 'music_format' => 'Reel', 'manual' => true,
    'words' => ['one' => 'x', 'many' => 'xs', 'identifier' => 'ID']]) === ['music_format must be one of CD, Vinyl, Cassette'], 'an unknown music format is caught');
check(Kinds::problems(['kind' => 'oldcds', 'name' => 'Old', 'source' => 'cds', 'manual' => true,
    'words' => ['one' => 'x', 'many' => 'xs', 'identifier' => 'ID']]) === [], 'the old source name cds still works');

echo "LEGO reads the same as before kinds existed\n";
$lego = Kinds::get('lego');
check(Kinds::conditions('lego') === ['', 'sealed', 'built', 'in_bin', 'partial', 'missing'], 'condition values');
check(Kinds::displayId('lego', '75347-1') === '75347' && Kinds::displayId('lego', '6876-2') === '6876-2', 'set numbers shown without -1');
check(array_keys(Kinds::fields('lego', 'filter')) === ['theme'], 'theme is the filter');
check(array_keys(Kinds::fields('lego', 'total')) === ['num_parts'], 'pieces are totalled');
$client = Kinds::client('lego');
check(array_column($client['sorts'], 'label') === ['Recently added', 'Set number', 'Name', 'Theme', 'Year (newest)', 'Year (oldest)', 'Pieces (most)'],
    'sort menu in the same order');
check($client['has_source'] && !$client['manual'], 'looked up, not typed in');

echo "Books\n";
$b = Kinds::client('books');
check($b['has_source'] && $b['manual'] && $b['words']['creator'] === 'Author', 'looked up by ISBN, can also be filled in by hand, with an author');
check(array_keys(Kinds::fields('books', 'filter')) === ['publisher'] && Kinds::displayId('books', '9780553380163') === '9780553380163', 'publisher filter; ISBN shown as stored');

echo "Generic\n";
$g = Kinds::client('generic');
check(!$g['has_source'] && $g['manual'] && $g['words']['identifier'] === null, 'filled in by hand, no identifier');
check(array_column($g['sorts'], 'value') === ['recent', 'name', 'year', 'year_old'], 'sorts without a number');
$src = new NoSource(Kinds::get('generic'));
check($src->classify('5702017583488') === ['type' => 'barcode', 'key' => '5702017583488'], 'a barcode is recognised');
check($src->classify('Catan') === null && $src->classify('5702017583487') === null, 'text and bad check digits are not');
check($src->resolve('barcode', '5702017583488')['status'] === 'not_found', 'and never looked up');

echo "Paint: store label codes\n";
check(Kinds::client('paint')['scan_codes'] === ['code_128', 'code_39'] && Kinds::client('generic')['scan_codes'] === [],
    'paint scans Code 128 and Code 39 labels; other kinds don\'t');
$paint = new NoSource(Kinds::get('paint'));
check($paint->classify('620126013120') !== null && $paint->classify('620126013120')['type'] === 'barcode', 'a tint-label order number is kept as the barcode');
check($paint->classify(' cmc26-944557 ') === ['type' => 'barcode', 'key' => 'CMC26-944557'], 'letters are upper-cased, spaces dropped');
check($paint->classify('4006381333931') === ['type' => 'barcode', 'key' => '4006381333931'], 'a retail barcode still reads as a GTIN');
check($paint->classify('ab') === null && $paint->classify('Eggshell, low luster') === null && $paint->classify(str_repeat('9', 41)) === null,
    'too short, prose and over-long codes are not');
check($src->classify('620126013121') === null, 'generic still only keeps retail barcodes');
check($paint->classify('620126013121') === ['type' => 'barcode', 'key' => '620126013121'], 'paint keeps a number that isn\'t a valid UPC, as read');
check(Kinds::problems(['kind' => 'x', 'name' => 'X', 'manual' => true, 'words' => ['one' => 'x', 'many' => 'xs'], 'scan_codes' => ['pdf417']])
    === ['scan_codes: "pdf417" must be one of code_128, code_39'], 'an unknown scan code format is caught');
check(Kinds::problems(['kind' => 'x', 'name' => 'X', 'source' => 'books', 'manual' => true, 'scan_codes' => ['code_128'],
    'words' => ['one' => 'x', 'many' => 'xs', 'identifier' => 'ISBN']]) !== [], 'a looked-up kind can\'t keep store codes');

echo "Editing a card's fields\n";
$sw = ['key' => 'swatch', 'label' => 'Swatch', 'type' => 'color'];
$n = ['key' => 'pages', 'label' => 'Pages', 'type' => 'int'];
$t = ['key' => 'sheen', 'label' => 'Sheen', 'type' => 'text'];
$bad = function ($f, $v) { try { Kinds::cleanField($f, $v); } catch (InvalidArgumentException $e) { return true; } return false; };
check(Kinds::cleanField($sw, 'AF714E') === '#af714e' && Kinds::cleanField($sw, ' #a06749 ') === '#a06749' && $bad($sw, 'red') && $bad($sw, '#abc'),
    'colors are stored as #rrggbb; anything else is refused');
check(Kinds::cleanField($n, '1,200') === 1200 && $bad($n, '12 pages') && Kinds::cleanField($t, "  Eggshell \n ") === 'Eggshell',
    'numbers and text are cleaned too');
check(Kinds::cleanField($t, '') === null && Kinds::cleanField($sw, null) === null, 'empty clears a field');
check(Kinds::problems(['kind' => 'x', 'name' => 'X', 'manual' => true, 'words' => ['one' => 'x', 'many' => 'xs'],
    'fields' => [['key' => 'c', 'label' => 'C', 'type' => 'color', 'filter' => true]]]) === ["fields[0]: a color can't be filtered or sorted on"], 'colors can\'t be filters');

echo "Unknown kinds and bad definitions\n";
$u = Kinds::get('eight_track');
check($u['kind'] === 'eight_track' && $u['source'] === null && $u['manual'], 'a drawer of an unknown kind still opens, filled in by hand');
$bad = Kinds::problems([
    'kind' => 'Bad Kind', 'source' => 'nowhere', 'words' => ['one' => 'x'],
    'fields' => [['key' => 'year'], ['key' => 'n', 'label' => 'N', 'total' => 'n']],
    'sorts' => ['pieces'], 'conditions' => ['ok' => 'OK'], 'links' => [['label' => 'L', 'url' => 'http://x']],
]);
check(count($bad) >= 8, 'a broken definition reports ' . count($bad) . ' problems');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
