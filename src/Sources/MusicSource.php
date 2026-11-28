<?php

/**
 * Music on a physical format (CDs, vinyl, cassettes): a barcode looked up on MusicBrainz.
 * Each kind names its format (music_format: CD, Vinyl or Cassette). The identifier is
 * the MusicBrainz release ID; details hold label, catalog number, country, format,
 * discs and tracks.
 *
 * One barcode often belongs to several releases (other countries, reissues). The
 * likeliest is chosen: the kind's format, then TC_MUSIC_COUNTRY, then the earliest date.
 * The person can pick another, and their pick is remembered for that barcode.
 * Every answer is cached: the release list under "barcode:<gtin>", and each release
 * under its ID, so choosing another one needs no request.
 *
 * Typed words search albums (MusicBrainz release groups). Picking one sends its
 * release-group link back as a typed capture; it is staged as the identifier
 * "group:<mbid>" and resolves to that album's likeliest release in the kind's format,
 * with the others offered the same way as several releases under one barcode (cached
 * under "group:<mbid>:<format>").
 *
 * MusicBrainz answers are facts about releases, not about a format, so every music kind
 * shares one cache, kept under the kind name 'cds' from when CDs were the only one.
 */
final class MusicSource implements LookupSource
{
    const CACHE_KIND = 'cds';
    const FORMATS = ['CD', 'Vinyl', 'Cassette'];
    const MBID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** @var InventoryRepository */
    private $repo;
    /** @var MusicBrainzClient */
    private $mb;
    /** @var string the format this kind collects: CD, Vinyl or Cassette */
    private $format;
    /** @var string the kind's word for one, for messages ("CD", "record", "cassette") */
    private $one;

    public function __construct(InventoryRepository $repo, MusicBrainzClient $mb, string $format = 'CD', string $one = 'CD')
    {
        $this->repo = $repo;
        $this->mb = $mb;
        $this->format = in_array($format, self::FORMATS, true) ? $format : 'CD';
        $this->one = $one;
    }

    private function country(): string
    {
        return defined('TC_MUSIC_COUNTRY') ? (string)TC_MUSIC_COUNTRY : '';
    }

    /** The chosen release, with a note if it isn't in this kind's format (a CD barcode scanned into vinyl). */
    private function found(array $best, int $n, string $several, string $single = 'musicbrainz'): array
    {
        $rec = self::record_of($best);
        if (self::formatRank((string)($best['details']['format'] ?? ''), $this->format) === 2) {
            $fmt = (string)($best['details']['format'] ?? '');
            return $rec + ['status' => 'found', 'match_source' => 'musicbrainz_several',
                'upc_title' => ($fmt !== '' ? 'MusicBrainz lists this as ' . $fmt : 'MusicBrainz doesn\'t say what format this is')
                    . ', not ' . ($this->format === 'CD' ? 'a CD' : strtolower($this->format))];
        }
        return $n === 1
            ? $rec + ['status' => 'found', 'match_source' => $single]
            : $rec + ['status' => 'found', 'match_source' => 'musicbrainz_several', 'upc_title' => $several];
    }

    /** A barcode, a release ID / musicbrainz.org release link, or an album (release-group) link. */
    public function classify(string $raw): ?array
    {
        $raw = trim($raw);
        if (preg_match('~(?:release-group/|^group:)([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})~i', $raw, $m)) {
            return ['type' => 'identifier', 'key' => 'group:' . strtolower($m[1])];
        }
        if (preg_match('~([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})~i', $raw, $m)) {
            return ['type' => 'identifier', 'key' => strtolower($m[1])];
        }
        $digits = preg_replace('/[\s-]/', '', $raw);
        if (ctype_digit($digits) && in_array(strlen($digits), [8, 12, 13, 14], true)) {
            $gtin = Capture::toGtin13($digits);
            return $gtin === null ? null : ['type' => 'barcode', 'key' => $gtin];
        }
        return null;
    }

    public function resolve(string $type, string $key): array
    {
        if ($type === 'identifier' && strncmp($key, 'group:', 6) === 0) {
            $releases = $this->releasesFor($key);
            if (!$releases) {
                return ['status' => 'not_found', 'message' => 'MusicBrainz lists no releases of that album. Add the ' . $this->one . ' by hand.'];
            }
            $n = count($releases);
            $what = self::hasFormat($releases, $this->format) ? ($this->format === 'CD' ? 'CD' : strtolower($this->format)) . ' releases' : 'releases';
            return $this->found(self::choose($releases, $this->country(), $this->format), $n, $n . ' ' . $what . ' of this album');
        }
        if ($type === 'identifier') {
            $rec = $this->record($key);
            return $rec === null
                ? ['status' => 'not_found', 'message' => 'MusicBrainz has no release with that ID.']
                : $rec + ['status' => 'found', 'match_source' => 'identifier'];
        }

        // A release someone picked for this barcode before.
        $map = $this->repo->barcodeMap($key, $this->repo->kind());
        if ($map) {
            $rec = $this->record($map['identifier']) ?? $this->repo->catalogRecord($map['identifier']);
            if ($rec !== null) {
                return $rec + ['status' => 'found', 'match_source' => 'barcode_map'];
            }
        }

        $releases = $this->releases($key);
        if (!$releases) {
            return ['status' => 'not_found', 'message' => 'MusicBrainz doesn\'t know this barcode. Add the ' . $this->one . ' by hand.'];
        }
        $n = count($releases);
        $albums = self::albumCount($releases);
        if ($albums > 1) {
            // Different albums under one barcode (a data mistake, or a reused code): don't guess.
            return ['status' => 'not_found', 'match_source' => 'musicbrainz_several',
                'upc_title' => $albums . ' different albums share this barcode on MusicBrainz',
                'message' => 'Pick yours from the list, or add the ' . $this->one . ' by hand.'];
        }
        // upc_title carries the note for the batch ("11 releases share…"); the page offers the others.
        return $this->found(self::choose($releases, $this->country(), $this->format), $n, $n . ' releases share this barcode');
    }

    public function record(string $mbid): ?array
    {
        if (!preg_match(self::MBID, $mbid)) {
            return null;
        }
        $c = $this->repo->lookupCache(self::CACHE_KIND, $mbid);
        if ($c) {
            if ((int)$c['found'] !== 1) {
                return null;
            }
            $d = json_decode((string)$c['data_json'], true);
            if (is_array($d)) {
                return $d;
            }
        }
        $r = $this->mb->release($mbid); // throws on failure; nothing cached
        if ($r === null) {
            $this->repo->putLookupCache(self::CACHE_KIND, $mbid, null, null);
            return null;
        }
        $rec = self::record_of($r);
        $this->repo->putLookupCache(self::CACHE_KIND, $mbid, $rec, null);
        return $rec;
    }

    /**
     * Every release with this barcode, likeliest first, each in the record shape plus
     * country and date for the chooser. Cached, including "none".
     */
    public function releases(string $gtin13): array
    {
        $c = $this->repo->lookupCache(self::CACHE_KIND, 'barcode:' . $gtin13);
        if ($c) {
            $d = json_decode((string)$c['data_json'], true);
            $list = (int)$c['found'] === 1 && is_array($d) ? ($d['releases'] ?? []) : [];
        } else {
            $res = $this->mb->search($gtin13); // throws on failure; nothing cached
            $list = $res['releases'];
            $this->repo->putLookupCache(self::CACHE_KIND, 'barcode:' . $gtin13, $list ? ['releases' => $list] : null, $res['raw_json']);
            foreach ($list as $r) {
                if (!$this->repo->lookupCache(self::CACHE_KIND, $r['identifier'])) {
                    $this->repo->putLookupCache(self::CACHE_KIND, $r['identifier'], self::record_of($r), null);
                }
            }
        }
        return $this->sorted($list);
    }

    private function sorted(array $list): array
    {
        $country = $this->country();
        $format = $this->format;
        usort($list, function ($a, $b) use ($country, $format) {
            return self::rank($a, $country, $format) <=> self::rank($b, $country, $format);
        });
        return $list;
    }

    /**
     * The releases to choose between for a staged item: those sharing its barcode, or the
     * releases of the album picked from a search ("group:<mbid>"; only the kind's format,
     * if it has any).
     */
    public function releasesFor(string $key): array
    {
        if (strncmp($key, 'group:', 6) !== 0) {
            return $this->releases($key);
        }
        $mbid = substr($key, 6);
        if (!preg_match(self::MBID, $mbid)) {
            return [];
        }
        // Cached per format: a vinyl collection asks MusicBrainz for the album's vinyl only.
        $cacheKey = $key . ':' . $this->format;
        $c = $this->repo->lookupCache(self::CACHE_KIND, $cacheKey);
        if ($c) {
            $d = json_decode((string)$c['data_json'], true);
            $list = (int)$c['found'] === 1 && is_array($d) ? ($d['releases'] ?? []) : [];
        } else {
            $list = $this->mb->groupReleases($mbid, $this->format); // throws on failure; nothing cached
            $this->repo->putLookupCache(self::CACHE_KIND, $cacheKey, $list ? ['releases' => $list] : null, null);
            foreach ($list as $r) {
                if (!$this->repo->lookupCache(self::CACHE_KIND, $r['identifier'])) {
                    $this->repo->putLookupCache(self::CACHE_KIND, $r['identifier'], self::record_of($r), null);
                }
            }
        }
        if (self::hasFormat($list, $this->format)) {
            $format = $this->format;
            $list = array_values(array_filter($list, function ($r) use ($format) {
                return self::formatRank((string)($r['details']['format'] ?? ''), $format) < 2;
            }));
        }
        return $this->sorted($list);
    }

    /** Albums matching typed words, best first. */
    public function searchAlbums(string $text): array
    {
        return $this->mb->searchAlbums($text);
    }

    private static function hasFormat(array $releases, string $format): bool
    {
        foreach ($releases as $r) {
            if (self::formatRank((string)($r['details']['format'] ?? ''), $format) < 2) {
                return true;
            }
        }
        return false;
    }

    /**
     * How well a release's format ("CD", '12" Vinyl', "CD + DVD") fits the wanted one:
     * 0 just that (any size of vinyl), 1 that among others or a variant ("Enhanced CD"), 2 not at all.
     */
    public static function formatRank(string $format, string $want): int
    {
        if (preg_match('/^(?:[\d.]+" )?' . preg_quote($want, '/') . '$/i', $format)) {
            return 0;
        }
        return stripos($format, $want) !== false ? 1 : 2;
    }

    /**
     * How many different albums the releases are: same artist and title (ignoring case and a
     * trailing note in brackets, e.g. "(Remastered)") count as one album in several versions.
     */
    public static function albumCount(array $releases): int
    {
        $seen = [];
        foreach ($releases as $r) {
            $title = preg_replace('/\s*[\(\[][^\)\]]*[\)\]]\s*$/u', '', (string)$r['title']);
            $seen[mb_strtolower((string)$r['creator'] . "\n" . trim((string)$title))] = true;
        }
        return count($seen);
    }

    /** The likeliest release: the wanted format, then the preferred country, then the earliest date. */
    public static function choose(array $releases, string $country, string $format = 'CD'): array
    {
        usort($releases, function ($a, $b) use ($country, $format) {
            return self::rank($a, $country, $format) <=> self::rank($b, $country, $format);
        });
        return $releases[0];
    }

    private static function rank(array $r, string $country, string $want): array
    {
        $formatRank = self::formatRank((string)($r['details']['format'] ?? ''), $want);
        $countryRank = $country !== '' && strcasecmp((string)($r['details']['country'] ?? ''), $country) === 0 ? 0 : 1;
        // A bare year ("1997") or month sorts after full dates in that year or month: an
        // exact date usually marks the original release, a vague one a club or later edition.
        $date = (string)($r['date'] ?? '');
        $date = $date === '' ? '9999' : (strlen($date) === 4 ? $date . '-13' : (strlen($date) === 7 ? $date . '-32' : $date));
        // Mail-order record-club pressings are rarely the copy someone means.
        $club = preg_match('/BMG Direct|Columbia House|Record Club|Music Club|Club Edition/i', (string)($r['details']['label'] ?? '')) ? 1 : 0;
        return [$formatRank, $countryRank, $club, $date, $r['identifier']];
    }

    /** The shared record shape (without the chooser-only date). */
    private static function record_of(array $r): array
    {
        unset($r['date']);
        return $r;
    }
}
