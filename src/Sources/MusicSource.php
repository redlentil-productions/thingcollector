<?php

/**
 * CDs: a barcode looked up on MusicBrainz. The identifier is the MusicBrainz release
 * ID; details hold label, catalog number, country, format, discs and tracks.
 *
 * One barcode often belongs to several releases (other countries, reissues). The
 * likeliest is chosen: a CD format, then TC_MUSIC_COUNTRY, then the earliest date.
 * The person can pick another, and their pick is remembered for that barcode.
 * Every answer is cached: the release list under "barcode:<gtin>", and each release
 * under its ID, so choosing another one needs no request.
 *
 * Typed words search albums (MusicBrainz release groups). Picking one sends its
 * release-group link back as a typed capture; it is staged as the identifier
 * "group:<mbid>" and resolves to that album's likeliest CD, with the others offered
 * the same way as several releases under one barcode (cached under "group:<mbid>").
 */
final class MusicSource implements LookupSource
{
    const KIND = 'cds';
    const MBID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** @var InventoryRepository */
    private $repo;
    /** @var MusicBrainzClient */
    private $mb;

    public function __construct(InventoryRepository $repo, MusicBrainzClient $mb)
    {
        $this->repo = $repo;
        $this->mb = $mb;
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
                return ['status' => 'not_found', 'message' => 'MusicBrainz lists no releases of that album. Add the CD by hand.'];
            }
            $rec = self::record_of(self::choose($releases, defined('TC_MUSIC_COUNTRY') ? (string)TC_MUSIC_COUNTRY : ''));
            $n = count($releases);
            return $n === 1
                ? $rec + ['status' => 'found', 'match_source' => 'musicbrainz']
                : $rec + ['status' => 'found', 'match_source' => 'musicbrainz_several',
                    'upc_title' => $n . ' ' . (self::hasCds($releases) ? 'CD releases' : 'releases') . ' of this album'];
        }
        if ($type === 'identifier') {
            $rec = $this->record($key);
            return $rec === null
                ? ['status' => 'not_found', 'message' => 'MusicBrainz has no release with that ID.']
                : $rec + ['status' => 'found', 'match_source' => 'identifier'];
        }

        // A release someone picked for this barcode before.
        $map = $this->repo->barcodeMap($key, self::KIND);
        if ($map) {
            $rec = $this->record($map['identifier']) ?? $this->repo->catalogRecord($map['identifier']);
            if ($rec !== null) {
                return $rec + ['status' => 'found', 'match_source' => 'barcode_map'];
            }
        }

        $releases = $this->releases($key);
        if (!$releases) {
            return ['status' => 'not_found', 'message' => 'MusicBrainz doesn\'t know this barcode. Add the CD by hand.'];
        }
        $n = count($releases);
        $albums = self::albumCount($releases);
        if ($albums > 1) {
            // Different albums under one barcode (a data mistake, or a reused code): don't guess.
            return ['status' => 'not_found', 'match_source' => 'musicbrainz_several',
                'upc_title' => $albums . ' different albums share this barcode on MusicBrainz',
                'message' => 'Pick yours from the list, or add the CD by hand.'];
        }
        $best = self::choose($releases, defined('TC_MUSIC_COUNTRY') ? (string)TC_MUSIC_COUNTRY : '');
        $rec = self::record_of($best);
        if ($n === 1) {
            return $rec + ['status' => 'found', 'match_source' => 'musicbrainz'];
        }
        // upc_title carries the note for the batch ("1 of 11 releases…"); the page offers the others.
        return $rec + ['status' => 'found', 'match_source' => 'musicbrainz_several',
            'upc_title' => $n . ' releases share this barcode'];
    }

    public function record(string $mbid): ?array
    {
        if (!preg_match(self::MBID, $mbid)) {
            return null;
        }
        $c = $this->repo->lookupCache(self::KIND, $mbid);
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
            $this->repo->putLookupCache(self::KIND, $mbid, null, null);
            return null;
        }
        $rec = self::record_of($r);
        $this->repo->putLookupCache(self::KIND, $mbid, $rec, null);
        return $rec;
    }

    /**
     * Every release with this barcode, likeliest first, each in the record shape plus
     * country and date for the chooser. Cached, including "none".
     */
    public function releases(string $gtin13): array
    {
        $c = $this->repo->lookupCache(self::KIND, 'barcode:' . $gtin13);
        if ($c) {
            $d = json_decode((string)$c['data_json'], true);
            $list = (int)$c['found'] === 1 && is_array($d) ? ($d['releases'] ?? []) : [];
        } else {
            $res = $this->mb->search($gtin13); // throws on failure; nothing cached
            $list = $res['releases'];
            $this->repo->putLookupCache(self::KIND, 'barcode:' . $gtin13, $list ? ['releases' => $list] : null, $res['raw_json']);
            foreach ($list as $r) {
                if (!$this->repo->lookupCache(self::KIND, $r['identifier'])) {
                    $this->repo->putLookupCache(self::KIND, $r['identifier'], self::record_of($r), null);
                }
            }
        }
        $country = defined('TC_MUSIC_COUNTRY') ? (string)TC_MUSIC_COUNTRY : '';
        usort($list, function ($a, $b) use ($country) {
            return self::rank($a, $country) <=> self::rank($b, $country);
        });
        return $list;
    }

    /**
     * The releases to choose between for a staged CD: those sharing its barcode, or the
     * releases of the album picked from a search ("group:<mbid>"; CDs only, if it has any).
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
        $c = $this->repo->lookupCache(self::KIND, $key);
        if ($c) {
            $d = json_decode((string)$c['data_json'], true);
            $list = (int)$c['found'] === 1 && is_array($d) ? ($d['releases'] ?? []) : [];
        } else {
            $list = $this->mb->groupReleases($mbid); // throws on failure; nothing cached
            $this->repo->putLookupCache(self::KIND, $key, $list ? ['releases' => $list] : null, null);
            foreach ($list as $r) {
                if (!$this->repo->lookupCache(self::KIND, $r['identifier'])) {
                    $this->repo->putLookupCache(self::KIND, $r['identifier'], self::record_of($r), null);
                }
            }
        }
        if (self::hasCds($list)) {
            $list = array_values(array_filter($list, function ($r) {
                return stripos((string)($r['details']['format'] ?? ''), 'CD') !== false;
            }));
        }
        $country = defined('TC_MUSIC_COUNTRY') ? (string)TC_MUSIC_COUNTRY : '';
        usort($list, function ($a, $b) use ($country) {
            return self::rank($a, $country) <=> self::rank($b, $country);
        });
        return $list;
    }

    /** Albums matching typed words, best first. */
    public function searchAlbums(string $text): array
    {
        return $this->mb->searchAlbums($text);
    }

    private static function hasCds(array $releases): bool
    {
        foreach ($releases as $r) {
            if (stripos((string)($r['details']['format'] ?? ''), 'CD') !== false) {
                return true;
            }
        }
        return false;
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

    /** The likeliest release: a plain CD, then the preferred country, then the earliest date. */
    public static function choose(array $releases, string $country): array
    {
        usort($releases, function ($a, $b) use ($country) {
            return self::rank($a, $country) <=> self::rank($b, $country);
        });
        return $releases[0];
    }

    private static function rank(array $r, string $country): array
    {
        $format = (string)($r['details']['format'] ?? '');
        $formatRank = $format === 'CD' ? 0 : (stripos($format, 'CD') !== false ? 1 : 2);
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
