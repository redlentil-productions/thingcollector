<?php
/**
 * How CDs are read from MusicBrainz answers and how a release is chosen when several
 * share a barcode. Uses saved answers in tests/fixtures; no network.
 *
 *   php tests/music_test.php
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/Capture.php';
require dirname(__DIR__) . '/src/HttpClient.php';
require dirname(__DIR__) . '/src/MusicBrainzClient.php';
require dirname(__DIR__) . '/src/Sources/LookupSource.php';
require dirname(__DIR__) . '/src/Sources/MusicSource.php';

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    if (!$ok) {
        $failures++;
    }
}

$fx = __DIR__ . '/fixtures';
$search = json_decode(file_get_contents("$fx/musicbrainz-search-077774644624.json"), true);
$releases = array_map([MusicBrainzClient::class, 'shape'], $search['releases']);

echo "Reading MusicBrainz answers\n";
check(count($releases) === 10, '10 releases in the saved search answer');
$us87 = null;
foreach ($releases as $r) {
    if ($r['identifier'] === 'fb70321f-78df-30ff-92de-21a4bc9ca16c') {
        $us87 = $r;
    }
}
check($us87 !== null && $us87['title'] === 'Abbey Road' && $us87['creator'] === 'The Beatles' && $us87['year'] === 1987,
    'title, artist and year');
check($us87['details']['label'] === 'Parlophone' && $us87['details']['country'] === 'US' && $us87['details']['format'] === 'CD'
    && $us87['details']['tracks'] === 17 && $us87['details']['discs'] === 1, 'label, country, format, tracks, discs');
check($us87['image_url'] === 'https://coverartarchive.org/release/fb70321f-78df-30ff-92de-21a4bc9ca16c/front-250', 'cover from the Cover Art Archive');

$one = MusicBrainzClient::shape(json_decode(file_get_contents("$fx/musicbrainz-release-fb70321f.json"), true));
check($one['identifier'] === $us87['identifier'] && $one['details']['tracks'] === 17 && $one['details']['catalog_no'] === $us87['details']['catalog_no'],
    'a direct release lookup reads the same as the search result');
$noCover = MusicBrainzClient::shape(['id' => 'x', 'title' => 'T', 'cover-art-archive' => ['front' => false]]);
check($noCover['image_url'] === null, 'no cover link when MusicBrainz says there is no front cover');
$multi = MusicBrainzClient::shape(['id' => 'x', 'title' => 'T',
    'artist-credit' => [['name' => 'Simon', 'joinphrase' => ' & '], ['name' => 'Garfunkel']],
    'media' => [['format' => 'CD', 'track-count' => 10], ['format' => 'CD', 'track-count' => 8]],
    'label-info' => [['label' => ['name' => 'Columbia'], 'catalog-number' => '[none]']]]);
check($multi['creator'] === 'Simon & Garfunkel' && $multi['details']['discs'] === 2 && $multi['details']['tracks'] === 18
    && $multi['details']['catalog_no'] === null, 'two artists, two discs, "[none]" catalog number');

echo "Choosing a release\n";
check(MusicSource::choose($releases, 'US')['identifier'] === 'fb70321f-78df-30ff-92de-21a4bc9ca16c', 'US: the earliest US release (1987-10-20)');
check(MusicSource::choose($releases, 'GB')['identifier'] === '9e53c190-5621-3848-8ae4-39ad9f7d9ace', 'GB: the 1987 UK release');
check(MusicSource::choose($releases, '')['date'] === '1987-10-20', 'no preference: the earliest exact date (1987-10-20), ahead of one dated only "1987"');
check(MusicSource::choose([
    ['identifier' => 'club', 'date' => '1997', 'details' => ['format' => 'CD', 'country' => 'US']],
    ['identifier' => 'orig', 'date' => '1997-07-01', 'details' => ['format' => 'CD', 'country' => 'US']],
    ['identifier' => 'month', 'date' => '1997-07', 'details' => ['format' => 'CD', 'country' => 'US']],
], 'US')['identifier'] === 'orig', 'a full date beats a bare year or month in the same year');
check(MusicSource::choose([
    ['identifier' => 'a', 'date' => '1997-07-01', 'details' => ['format' => 'CD', 'country' => 'US', 'label' => 'BMG Direct Marketing, Inc. / Capitol Records']],
    ['identifier' => 'b', 'date' => '1997-07-01', 'details' => ['format' => 'CD', 'country' => 'US', 'label' => 'Capitol Records']],
], 'US')['identifier'] === 'b', 'a record-club pressing loses to the regular release');
$mixed = [
    ['identifier' => 'a', 'date' => '1990', 'details' => ['format' => 'Enhanced CD', 'country' => 'US']],
    ['identifier' => 'b', 'date' => '1999', 'details' => ['format' => 'CD', 'country' => 'DE']],
    ['identifier' => 'c', 'date' => '1985', 'details' => ['format' => 'Cassette', 'country' => 'US']],
];
check(MusicSource::choose($mixed, 'US')['identifier'] === 'b', 'a plain CD beats the preferred country');
check(MusicSource::choose([$mixed[0], $mixed[2]], 'US')['identifier'] === 'a', 'any kind of CD beats a cassette');

check(MusicSource::albumCount($releases) === 1, 'the 10 Abbey Road releases are one album');
check(MusicSource::albumCount([['title' => 'Abbey Road', 'creator' => 'The Beatles'], ['title' => 'Abbey Road (Remastered)', 'creator' => 'the beatles']]) === 1,
    'a "(Remastered)" note and letter case don\'t make a different album');
check(MusicSource::albumCount([['title' => 'Acoustic Dreams', 'creator' => 'Dream Theater'], ['title' => 'Abbey Road', 'creator' => 'The Beatles']]) === 2,
    'different albums under one barcode are spotted');

echo "Reading what's scanned or typed\n";
$src = (new ReflectionClass(MusicSource::class))->newInstanceWithoutConstructor();
check($src->classify('077774644624') === ['type' => 'barcode', 'key' => '0077774644624'], 'a 12-digit UPC');
check($src->classify('https://musicbrainz.org/release/FB70321F-78DF-30FF-92DE-21A4BC9CA16C')
    === ['type' => 'identifier', 'key' => 'fb70321f-78df-30ff-92de-21a4bc9ca16c'], 'a pasted MusicBrainz release link');
check($src->classify('Abbey Road') === null && $src->classify('077774644625') === null, 'text and bad check digits are refused');

check($src->classify('https://musicbrainz.org/release-group/9162580E-5DF4-32DE-80CC-F45A8D8A9B1D')
    === ['type' => 'identifier', 'key' => 'group:9162580e-5df4-32de-80cc-f45a8d8a9b1d'], 'an album (release-group) link becomes group:<id>');
check($src->classify('group:9162580e-5df4-32de-80cc-f45a8d8a9b1d')['key'] === 'group:9162580e-5df4-32de-80cc-f45a8d8a9b1d',
    'group:<id> reads back the same, so a staged album can be looked up again');

echo "Searching albums by words\n";
check(MusicBrainzClient::words('  The Beatles: "Abbey Road" (Remastered) AND ') === ['the', 'beatles', 'abbey', 'road', 'remastered'],
    'words: lower case, query characters and AND/OR/NOT dropped, no repeats');
check(MusicBrainzClient::words('*** ::') === [], 'nothing left to search for');
$groups = json_decode(file_get_contents("$fx/musicbrainz-albums-beatles-abbey-road.json"), true)['release-groups'];
$ranked = MusicBrainzClient::rankAlbums(MusicBrainzClient::words('beatles abbey road'), $groups);
check($ranked[0]['id'] === '9162580e-5df4-32de-80cc-f45a8d8a9b1d' && $ranked[0]['creator'] === 'The Beatles'
    && $ranked[0]['title'] === 'Abbey Road' && $ranked[0]['year'] === 1969 && $ranked[0]['type'] === 'Album',
    'the real Abbey Road ranks first, ahead of oddities whose titles hold every word');
check(count($ranked) === 8, 'at most 8 albums are offered');

$rels = array_map([MusicBrainzClient::class, 'shape'], json_decode(file_get_contents("$fx/musicbrainz-group-9162580e.json"), true)['releases']);
check(count($rels) === 75, 'all 75 releases of the album are read');
$best = MusicSource::choose($rels, 'US');
check(stripos((string)$best['details']['format'], 'CD') !== false && $best['title'] === 'Abbey Road', 'the album resolves to a CD release, not vinyl');

echo "Vinyl and cassettes\n";
check(MusicSource::formatRank('12" Vinyl', 'Vinyl') === 0 && MusicSource::formatRank('Vinyl', 'Vinyl') === 0 && MusicSource::formatRank('7" Vinyl', 'Vinyl') === 0,
    'any size of vinyl is vinyl');
check(MusicSource::formatRank('CD', 'CD') === 0 && MusicSource::formatRank('Enhanced CD', 'CD') === 1 && MusicSource::formatRank('CD + DVD', 'CD') === 1
    && MusicSource::formatRank('Cassette', 'CD') === 2 && MusicSource::formatRank('', 'Vinyl') === 2, 'variants and mixed formats rank after the plain format');
$v = MusicSource::choose($rels, 'US', 'Vinyl');
check($v['details']['format'] === '12" Vinyl' && $v['date'] === '1969-10-01', 'a vinyl collection gets the 1969 US LP of Abbey Road');
$t = MusicSource::choose($rels, 'US', 'Cassette');
check($t['details']['format'] === 'Cassette', 'a cassette collection gets a cassette');
check(MusicSource::choose($rels, 'US')['details']['format'] === 'CD', 'CDs are still the default');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
