<?php

/**
 * Books: an ISBN (typed with or without dashes, or the 978/979 barcode on the back)
 * looked up on Open Library. The identifier is the ISBN-13; details hold publisher
 * and pages. Answers are cached, misses included.
 */
final class BookSource implements LookupSource
{
    const KIND = 'books';

    /** @var InventoryRepository */
    private $repo;
    /** @var OpenLibraryClient */
    private $ol;

    public function __construct(InventoryRepository $repo, OpenLibraryClient $ol)
    {
        $this->repo = $repo;
        $this->ol = $ol;
    }

    /**
     * An ISBN, typed (ISBN-10 or ISBN-13, dashes allowed) or scanned (the 978/979
     * barcode on the back is the ISBN-13), is an identifier. Any other valid barcode is
     * classified as a barcode, so the person is asked to type the ISBN for it.
     */
    public function classify(string $raw): ?array
    {
        $compact = strtoupper(preg_replace('/[\s-]/', '', trim($raw)) ?? '');
        $isbn = Isbn::normalize($compact);
        if ($isbn !== null) {
            return ['type' => 'identifier', 'key' => $isbn];
        }
        if (ctype_digit($compact) && in_array(strlen($compact), [8, 12, 13, 14], true)) {
            $gtin = Capture::toGtin13($compact);
            if ($gtin !== null) {
                return ['type' => 'barcode', 'key' => $gtin];
            }
        }
        return null;
    }

    public function resolve(string $type, string $key): array
    {
        if ($type === 'barcode') {
            // A mass-market paperback's UPC or a price sticker: the ISBN is printed elsewhere.
            // Once someone has typed it for this barcode, it is remembered.
            $map = $this->repo->barcodeMap($key, self::KIND);
            if ($map) {
                $rec = $this->record($map['identifier']) ?? $this->repo->catalogRecord($map['identifier']);
                if ($rec !== null) {
                    return $rec + ['status' => 'found', 'match_source' => 'barcode_map'];
                }
            }
            return ['status' => 'not_found', 'message' => 'That barcode isn\'t an ISBN. Type the ISBN from the back cover or copyright page.'];
        }
        $rec = $this->record($key);
        if ($rec === null) {
            return ['status' => 'not_found', 'message' => 'Open Library doesn\'t know ISBN ' . Isbn::display($key) . '. Check the number, or add the book by hand.'];
        }
        return $rec + ['status' => 'found', 'match_source' => 'identifier'];
    }

    public function record(string $isbn13): ?array
    {
        $c = $this->repo->lookupCache(self::KIND, $isbn13);
        if ($c) {
            if ((int)$c['found'] !== 1) {
                return null;
            }
            $d = json_decode((string)$c['data_json'], true);
            if (is_array($d)) {
                return $d;
            }
        }
        $r = $this->ol->lookup($isbn13); // throws on failure; nothing cached
        if (!$r['found']) {
            $this->repo->putLookupCache(self::KIND, $isbn13, null, $r['raw_json']);
            return null;
        }
        $rec = [
            'identifier' => $isbn13,
            'title' => $r['title'],
            'creator' => $r['author'],
            'year' => $r['year'],
            'image_url' => $r['cover_url'],
            'details' => ['publisher' => $r['publisher'], 'pages' => $r['pages']],
        ];
        $this->repo->putLookupCache(self::KIND, $isbn13, $rec, $r['raw_json']);
        return $rec;
    }
}
