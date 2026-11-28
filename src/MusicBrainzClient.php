<?php

/**
 * CD releases from MusicBrainz (https://musicbrainz.org/doc/MusicBrainz_API).
 *
 * - search(): every release with a barcode, in one request. Search results already
 *   carry title, artist, date, country, label, catalog number, formats and track
 *   count, so a scan needs nothing else.
 * - release(): one release by its MusicBrainz ID, when someone types or pastes it.
 *
 * MusicBrainz asks for at most about one request per second per server and answers
 * 503 when busy. Requests are spaced at least a second apart across all PHP
 * processes (a small lock file next to the database), and 503/429 become "try
 * again", never "not found". Its data is public domain (CC0).
 */
final class MusicBrainzClient
{
    const MIN_INTERVAL_US = 1100000;

    /**
     * Releases whose barcode is this GTIN-13 (or its 12-digit UPC form).
     * @return array{releases:array[],raw_json:string}
     * @throws UpstreamException
     */
    public function search(string $gtin13): array
    {
        $forms = [$gtin13];
        if ($gtin13[0] === '0') {
            $forms[] = substr($gtin13, 1); // UPC-A as printed on most North American CDs
        }
        $q = 'barcode:(' . implode(' OR ', $forms) . ')';
        $body = $this->get('/release/?' . http_build_query(['query' => $q, 'limit' => 25, 'fmt' => 'json']));
        $d = HttpClient::json($body, 'MusicBrainz');
        $out = [];
        foreach ($d['releases'] ?? [] as $r) {
            // The search index is fuzzy; keep exact barcode matches only.
            if (in_array(preg_replace('/\D/', '', (string)($r['barcode'] ?? '')), $forms, true)) {
                $out[] = self::shape($r);
            }
        }
        return ['releases' => $out, 'raw_json' => $body];
    }

    /**
     * Albums (MusicBrainz release groups) matching typed words. Each word must appear in
     * the title or the artist. MusicBrainz's own ranking favours odd exact titles, so the
     * answers are re-ranked: every word matched first, then the most-released albums.
     * @return array<int,array{id:string,title:string,creator:?string,year:?int,type:?string,releases:int}>
     * @throws UpstreamException
     */
    public function searchAlbums(string $text, int $limit = 8): array
    {
        $words = self::words($text);
        if (!$words) {
            return [];
        }
        $parts = [];
        foreach ($words as $w) {
            $parts[] = '(releasegroup:' . $w . ' OR artist:' . $w . ')';
        }
        $q = implode(' AND ', $parts);
        $body = $this->get('/release-group/?' . http_build_query(['query' => $q, 'limit' => 25, 'fmt' => 'json']));
        return self::rankAlbums($words, HttpClient::json($body, 'MusicBrainz')['release-groups'] ?? [], $limit);
    }

    /** Search answers in the app's shape, best first: every word matched, then most releases. */
    public static function rankAlbums(array $words, array $groups, int $limit = 8): array
    {
        $out = [];
        foreach ($groups as $i => $g) {
            $album = self::shapeAlbum($g);
            $album['_order'] = [-self::wordsMatched($words, $album), -$album['releases'], $i];
            $out[] = $album;
        }
        usort($out, function ($a, $b) {
            return $a['_order'] <=> $b['_order'];
        });
        return array_map(function ($a) {
            unset($a['_order']);
            return $a;
        }, array_slice($out, 0, $limit));
    }

    /**
     * Releases of one album (release group), in the shape shape() gives. With a format
     * (CD, Vinyl, Cassette), only releases with that format are asked for, so an album with
     * hundreds of releases still finds its few cassettes in one request. If it has none,
     * or no format is given, the first 100 releases of any format.
     * @throws UpstreamException
     */
    public function groupReleases(string $groupMbid, ?string $format = null): array
    {
        if ($format !== null && preg_match('/^[A-Za-z]+$/', $format)) {
            // MusicBrainz matches a format's whole name, and most records are listed by size.
            $match = $format === 'Vinyl' ? '(vinyl OR "12\" vinyl" OR "10\" vinyl" OR "7\" vinyl")' : $format;
            $body = $this->get('/release/?' . http_build_query(['query' => 'rgid:' . $groupMbid . ' AND format:' . $match,
                'limit' => 100, 'fmt' => 'json']));
            $found = HttpClient::json($body, 'MusicBrainz')['releases'] ?? [];
            if ($found) {
                return array_map([self::class, 'shape'], $found);
            }
        }
        $body = $this->get('/release?' . http_build_query(['release-group' => $groupMbid, 'inc' => 'artist-credits labels media',
            'limit' => 100, 'fmt' => 'json']), true);
        if ($body === null) {
            return [];
        }
        $d = HttpClient::json($body, 'MusicBrainz');
        return array_map([self::class, 'shape'], $d['releases'] ?? []);
    }

    /** One search answer in the app's shape. */
    public static function shapeAlbum(array $g): array
    {
        $date = (string)($g['first-release-date'] ?? '');
        return [
            'id' => (string)$g['id'],
            'title' => (string)($g['title'] ?? ''),
            'creator' => self::artist($g['artist-credit'] ?? []),
            'year' => preg_match('/^(\d{4})/', $date, $m) ? (int)$m[1] : null,
            'type' => isset($g['primary-type']) ? (string)$g['primary-type'] : null,
            'releases' => (int)($g['count'] ?? count($g['releases'] ?? [])),
        ];
    }

    /** Search words, stripped of the query language's special characters. */
    public static function words(string $text): array
    {
        $clean = preg_replace('#[+\-&|!(){}\[\]^"~*?:\\\\/]+#u', ' ', $text);
        $words = preg_split('/\s+/u', mb_strtolower(trim((string)$clean)), -1, PREG_SPLIT_NO_EMPTY);
        return array_slice(array_values(array_unique(array_filter($words, function ($w) {
            return !in_array($w, ['and', 'or', 'not'], true); // query-language words
        }))), 0, 10);
    }

    private static function wordsMatched(array $words, array $album): int
    {
        $hay = mb_strtolower($album['title'] . ' ' . (string)$album['creator']);
        $n = 0;
        foreach ($words as $w) {
            if (mb_strpos($hay, $w) !== false) {
                $n++;
            }
        }
        return $n;
    }

    private static function artist(array $credits): ?string
    {
        $artist = '';
        foreach ($credits as $c) {
            $artist .= ($c['name'] ?? ($c['artist']['name'] ?? '')) . ($c['joinphrase'] ?? '');
        }
        return $artist !== '' ? $artist : null;
    }

    /**
     * One release by MusicBrainz ID, or null if there is no such release.
     * @throws UpstreamException
     */
    public function release(string $mbid): ?array
    {
        $body = $this->get('/release/' . rawurlencode($mbid) . '?' . http_build_query(['inc' => 'artist-credits labels media', 'fmt' => 'json']), true);
        if ($body === null) {
            return null;
        }
        return self::shape(HttpClient::json($body, 'MusicBrainz'));
    }

    /**
     * A search result or a release, in the app's shared record shape plus the facts
     * used to choose between releases (country, date, formats).
     */
    public static function shape(array $r): array
    {
        $artist = (string)self::artist($r['artist-credit'] ?? []);
        $media = $r['media'] ?? [];
        $formats = array_values(array_unique(array_filter(array_map(function ($m) {
            return isset($m['format']) ? (string)$m['format'] : '';
        }, $media))));
        $tracks = $r['track-count'] ?? array_sum(array_map(function ($m) {
            return (int)($m['track-count'] ?? 0);
        }, $media));
        // A release can have several labels and catalog numbers, listed in a different
        // order by search and by lookup: keep them all, sorted, so a card reads the same either way.
        $labels = [];
        $catalogs = [];
        foreach ($r['label-info'] ?? [] as $li) {
            if (!empty($li['label']['name']) && $li['label']['name'] !== '[no label]') {
                $labels[] = (string)$li['label']['name'];
            }
            if (!empty($li['catalog-number']) && $li['catalog-number'] !== '[none]') {
                $catalogs[] = (string)$li['catalog-number'];
            }
        }
        $labels = array_values(array_unique($labels));
        $catalogs = array_values(array_unique($catalogs));
        sort($labels);
        sort($catalogs);
        $date = isset($r['date']) ? (string)$r['date'] : '';
        $hasCover = $r['cover-art-archive']['front'] ?? null; // only known on direct lookups
        return [
            'identifier' => (string)$r['id'],
            'title' => (string)($r['title'] ?? ''),
            'creator' => $artist !== '' ? $artist : null,
            'year' => preg_match('/^(\d{4})/', $date, $m) ? (int)$m[1] : null,
            'image_url' => $hasCover === false ? null : 'https://coverartarchive.org/release/' . rawurlencode((string)$r['id']) . '/front-250',
            'details' => [
                'label' => $labels ? implode(' / ', $labels) : null,
                'catalog_no' => $catalogs ? implode(' / ', $catalogs) : null,
                'country' => isset($r['country']) ? (string)$r['country'] : null,
                'format' => $formats ? implode(' + ', $formats) : null,
                'discs' => $media ? count($media) : null,
                'tracks' => $tracks > 0 ? (int)$tracks : null,
            ],
            'date' => $date,
        ];
    }

    /** Body of a 200 answer; null on 404 when $nullOn404; UpstreamException otherwise. */
    private function get(string $pathAndQuery, bool $nullOn404 = false): ?string
    {
        $url = rtrim(TC_MUSICBRAINZ_BASE, '/') . $pathAndQuery;
        $this->wait();
        $res = HttpClient::get($url);
        // MusicBrainz is often briefly busy: two more tries, after 1.5 and 3 seconds, then give up.
        foreach ([1500000, 3000000] as $pause) {
            if ($res['status'] !== 503) {
                break;
            }
            usleep($pause);
            $this->wait();
            $res = HttpClient::get($url);
        }
        if ($res['status'] === 404 && $nullOn404) {
            return null;
        }
        if ($res['status'] === 503 || $res['status'] === 429) {
            throw new UpstreamException('MusicBrainz is busy right now. Try again in a moment.');
        }
        if ($res['status'] === 400 && $nullOn404) {
            return null; // not a valid release ID
        }
        if ($res['status'] !== 200) {
            throw new UpstreamException('MusicBrainz answered HTTP ' . $res['status'] . '.');
        }
        return $res['body'];
    }

    /** Space requests at least MIN_INTERVAL_US apart, across every PHP process on this server. */
    private function wait(): void
    {
        $file = dirname(TC_DB_PATH) . '/musicbrainz.throttle';
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            usleep(self::MIN_INTERVAL_US); // can't coordinate: be slow instead
            return;
        }
        try {
            flock($fh, LOCK_EX);
            $last = (float)stream_get_contents($fh);
            $waitUs = (int)(($last + self::MIN_INTERVAL_US / 1e6 - microtime(true)) * 1e6);
            if ($waitUs > 0) {
                usleep(min($waitUs, self::MIN_INTERVAL_US));
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string)microtime(true));
            fflush($fh);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
