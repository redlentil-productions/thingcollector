<?php

/**
 * LEGO lookups: set numbers on Rebrickable; box barcodes via learned matches, then
 * UPCitemdb's retail listing title, then Rebrickable. Caches first, outside APIs
 * only on a miss. details: theme, subtheme, num_parts.
 */
final class LegoSource implements LookupSource
{
    const KIND = 'lego';

    /** @var InventoryRepository */
    private $repo;
    /** @var RebrickableClient */
    private $sets;
    /** @var UpcClient */
    private $upc;

    public function __construct(InventoryRepository $repo, RebrickableClient $sets, UpcClient $upc)
    {
        $this->repo = $repo;
        $this->sets = $sets;
        $this->upc = $upc;
    }

    /** Box barcode, typed set number, or the QR code on LEGO instructions. */
    public function classify(string $raw): ?array
    {
        return Capture::classify($raw);
    }

    /**
     * @param string $inputType 'identifier' (a set number) or 'barcode' (a GTIN-13)
     * @return array status ('found'|'not_found') + record fields + match_source, upc_title, message
     */
    public function resolve(string $inputType, string $key): array
    {
        if ($inputType === 'identifier') {
            $rec = $this->record($key);
            if ($rec === null) {
                return ['status' => 'not_found', 'message' => 'Set ' . Capture::displayNumber($key) . ' isn\'t in Rebrickable. Check the number, or add it by name.'];
            }
            return $rec + ['status' => 'found', 'match_source' => 'identifier'];
        }
        return $this->resolveBarcode($key);
    }

    private function resolveBarcode(string $gtin): array
    {
        // 1. Something we learned before (user-confirmed or earlier automatic match).
        $map = $this->repo->barcodeMap($gtin, self::KIND);
        if ($map) {
            // A set you named by hand isn't in Rebrickable, so read it back from the catalog.
            $rec = $this->record($map['identifier']) ?? $this->repo->catalogRecord($map['identifier']);
            if ($rec !== null) {
                return $rec + ['status' => 'found', 'match_source' => 'barcode_map'];
            }
        }

        // 2. Retail barcode database -> product title -> candidate set numbers.
        $cached = $this->repo->upcCache($gtin);
        if ($cached) {
            $decoded = json_decode((string)$cached['titles'], true) ?: [];
            $titles = $decoded['titles'] ?? [];
            $models = $decoded['models'] ?? [];
            $found = (int)$cached['found'] === 1;
        } else {
            $r = $this->upc->lookup($gtin); // throws on failure; nothing cached
            $this->repo->putUpcCache($gtin, $r['found'], $r['titles'], $r['models'], $r['raw_json']);
            $titles = $r['titles'];
            $models = $r['models'];
            $found = $r['found'];
        }

        if (!$found) {
            return ['status' => 'not_found', 'message' => 'This barcode isn\'t in the retail database. Type the set number printed on the box.'];
        }
        $title = $titles[0] ?? null;
        foreach (UpcClient::candidates($titles, $models) as $n) {
            $rec = $this->record($n . '-1');
            if ($rec !== null) {
                $this->repo->putBarcodeMap($gtin, self::KIND, $rec['identifier'], 'upcitemdb');
                return $rec + ['status' => 'found', 'match_source' => 'upcitemdb', 'upc_title' => $title];
            }
        }
        return [
            'status' => 'not_found',
            'upc_title' => $title,
            'message' => 'Found a listing but no set number in it. Type the set number printed on the box.',
        ];
    }

    /** The record for a set number (cached, or from Rebrickable), or null for a confirmed miss. */
    public function record(string $setNum): ?array
    {
        $c = $this->repo->lookupCache(self::KIND, $setNum);
        if ($c) {
            if ((int)$c['found'] !== 1) {
                return null;
            }
            $d = json_decode((string)$c['data_json'], true);
            if (is_array($d)) {
                return self::shape($d);
            }
        }
        $r = $this->sets->lookupSet($setNum);
        if (!$r['found']) {
            $this->repo->putLookupCache(self::KIND, $setNum, null, $r['raw_json']);
            return null;
        }
        list($theme, $sub, $themeOk) = $this->themeNames($r['theme_id']);
        $rec = self::shape([
            'identifier' => $r['set_num'],
            'title' => $r['name'],
            'year' => $r['year'],
            'image_url' => $r['image_url'] ?? null,
            'details' => ['theme' => $theme, 'subtheme' => $sub, 'num_parts' => $r['num_parts']],
        ]);
        if ($themeOk) { // otherwise fetch again next time, so the theme fills in
            $this->repo->putLookupCache(self::KIND, $setNum, $rec, $r['raw_json']);
            if ($r['set_num'] !== $setNum) {
                $this->repo->putLookupCache(self::KIND, $r['set_num'], $rec, $r['raw_json']);
            }
        }
        return $rec;
    }

    private static function shape(array $r): array
    {
        $d = is_array($r['details'] ?? null) ? $r['details'] : [];
        return [
            'identifier' => (string)$r['identifier'],
            'title' => $r['title'] ?? null,
            'creator' => $r['creator'] ?? null,
            'year' => isset($r['year']) ? (int)$r['year'] : null,
            'image_url' => $r['image_url'] ?? null,
            'details' => [
                'theme' => $d['theme'] ?? null,
                'subtheme' => $d['subtheme'] ?? null,
                'num_parts' => isset($d['num_parts']) ? (int)$d['num_parts'] : null,
            ],
        ];
    }

    /**
     * Top-level theme plus the direct theme when it differs, e.g. ["Star Wars", "Microfighters"].
     * A theme-name failure never blocks the set itself.
     * @return array{0:?string,1:?string,2:bool}
     */
    private function themeNames($themeId): array
    {
        if (!$themeId) {
            return [null, null, true];
        }
        try {
            $chain = [];
            $id = (int)$themeId;
            for ($i = 0; $id && $i < 5; $i++) {
                $t = $this->repo->legoTheme($id);
                if (!$t) {
                    $f = $this->sets->theme($id);
                    $this->repo->putLegoTheme($f['id'], $f['name'], $f['parent_id']);
                    $t = ['name' => $f['name'], 'parent_id' => $f['parent_id']];
                }
                $chain[] = $t['name'];
                $id = $t['parent_id'] ? (int)$t['parent_id'] : 0;
            }
            if (!$chain) {
                return [null, null, true];
            }
            $root = end($chain);
            $direct = $chain[0];
            return [$root, $direct !== $root ? $direct : null, true];
        } catch (UpstreamException $e) {
            return [null, null, false];
        }
    }
}
