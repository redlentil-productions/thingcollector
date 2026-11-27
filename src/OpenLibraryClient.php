<?php

/**
 * Book details by ISBN-13 from Open Library (ported from StackScanner).
 *
 *   1. GET /isbn/{isbn}.json: the edition with that exact ISBN (title, publisher,
 *      publish date, pages, this edition's cover). A 404 is a normal "not found".
 *   2. GET /search.json?isbn=...&fields=author_name: edition records only carry
 *      author keys, so this one small request turns them into names. If it fails,
 *      the book still comes back with whatever author text the edition has.
 *   3. If the edition route 404s, /search.json with full fields, which sometimes
 *      knows an ISBN the edition route doesn't.
 *
 * Open Library data is open (CC0); covers come from covers.openlibrary.org.
 */
final class OpenLibraryClient
{
    /**
     * @return array found + title, author, publisher, year, pages, cover_url, raw_json
     * @throws UpstreamException on anything that isn't a clean answer
     */
    public function lookup(string $isbn13): array
    {
        $edition = $this->getJson('/isbn/' . rawurlencode($isbn13) . '.json');
        if ($edition !== null && !empty($edition['title'])) {
            return [
                'found' => true,
                'title' => self::fullTitle($edition),
                'author' => $this->authorNames($isbn13, $edition),
                'publisher' => isset($edition['publishers'][0]) ? (string)$edition['publishers'][0] : null,
                'year' => self::year($edition['publish_date'] ?? null),
                'pages' => isset($edition['number_of_pages']) && (int)$edition['number_of_pages'] > 0 ? (int)$edition['number_of_pages'] : null,
                'cover_url' => self::coverUrl($edition['covers'] ?? []),
                'raw_json' => json_encode($edition, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null,
            ];
        }

        $search = $this->getJson('/search.json?' . http_build_query([
            'isbn' => $isbn13,
            'fields' => 'title,author_name,cover_i,publisher,first_publish_year,number_of_pages_median',
            'limit' => 1,
        ]));
        $doc = $search['docs'][0] ?? null;
        if (is_array($doc) && !empty($doc['title'])) {
            $publishers = $doc['publisher'] ?? [];
            return [
                'found' => true,
                'title' => (string)$doc['title'],
                'author' => !empty($doc['author_name']) ? implode(', ', array_slice($doc['author_name'], 0, 3)) : null,
                // Search results are work-level: the publisher list spans every edition,
                // so only trust it when there's exactly one.
                'publisher' => count($publishers) === 1 ? (string)$publishers[0] : null,
                'year' => isset($doc['first_publish_year']) ? (int)$doc['first_publish_year'] : null,
                'pages' => isset($doc['number_of_pages_median']) ? (int)$doc['number_of_pages_median'] : null,
                'cover_url' => isset($doc['cover_i']) ? self::coverUrl([$doc['cover_i']]) : null,
                'raw_json' => json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null,
            ];
        }
        return ['found' => false, 'raw_json' => null];
    }

    private static function fullTitle(array $edition): string
    {
        $title = (string)$edition['title'];
        if (!empty($edition['subtitle'])) {
            $title .= ': ' . $edition['subtitle'];
        }
        return $title;
    }

    /** "1988", "March 1988", "1988-03-01" -> 1988. */
    private static function year($publishDate): ?int
    {
        if (is_string($publishDate) && preg_match('/\b(1[4-9]\d\d|20\d\d)\b/', $publishDate, $m)) {
            return (int)$m[1];
        }
        return null;
    }

    /** Author names for an edition. A failed request falls back to the edition's own text. */
    private function authorNames(string $isbn13, array $edition): ?string
    {
        try {
            $search = $this->getJson('/search.json?' . http_build_query([
                'isbn' => $isbn13, 'fields' => 'author_name', 'limit' => 1,
            ]));
            $names = $search['docs'][0]['author_name'] ?? [];
            if (!empty($names)) {
                return implode(', ', array_slice($names, 0, 3));
            }
        } catch (UpstreamException $e) {
            // fall through to the edition record
        }
        foreach (['by_statement', 'author'] as $field) {
            if (!empty($edition[$field])) {
                $v = $edition[$field];
                return is_array($v) ? implode(', ', array_map('strval', $v)) : (string)$v;
            }
        }
        return null;
    }

    private static function coverUrl(array $coverIds): ?string
    {
        foreach ($coverIds as $id) {
            // Open Library uses -1 for a deleted or placeholder cover.
            if (is_numeric($id) && (int)$id > 0) {
                return 'https://covers.openlibrary.org/b/id/' . (int)$id . '-M.jpg';
            }
        }
        return null;
    }

    /** Decoded JSON, null on 404 (a normal "not found"), UpstreamException on anything else. */
    private function getJson(string $pathAndQuery): ?array
    {
        $res = HttpClient::get(rtrim(TC_OPENLIBRARY_BASE, '/') . $pathAndQuery);
        if ($res['status'] === 404) {
            return null;
        }
        if ($res['status'] === 429) {
            throw new UpstreamException('Open Library is busy; try again in a few seconds.');
        }
        if ($res['status'] !== 200) {
            throw new UpstreamException('Open Library answered HTTP ' . $res['status'] . '.');
        }
        return HttpClient::json($res['body'], 'Open Library');
    }
}
