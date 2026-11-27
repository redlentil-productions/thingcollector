<?php

/**
 * Turns a normalised key into set details, using the caches first and the
 * outside APIs only on a miss. Throws UpstreamException for failures that
 * must be retried rather than cached.
 */
final class Resolver
{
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

    /**
     * @return array status ('found'|'not_found') + set fields + match_source, upc_title, message
     */
    public function resolve(string $kind, string $key): array
    {
        if ($kind === 'set') {
            $set = $this->setDetails($key);
            if ($set === null) {
                return ['status' => 'not_found', 'message' => 'Set ' . Capture::displayNumber($key) . ' isn\'t in Rebrickable. Check the number, or add it by name.'];
            }
            return $set + ['status' => 'found', 'match_source' => 'set_number'];
        }
        return $this->resolveBarcode($key);
    }

    private function resolveBarcode(string $gtin): array
    {
        // 1. Something we learned before (user-confirmed or earlier automatic match).
        $map = $this->repo->barcodeMap($gtin);
        if ($map) {
            // A set you named by hand isn't in Rebrickable, so read it back from the inventory.
            $set = $this->setDetails($map['set_num']) ?? $this->repo->inventoryDetails($map['set_num']);
            if ($set !== null) {
                return $set + ['status' => 'found', 'match_source' => 'barcode_map'];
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
            $set = $this->setDetails($n . '-1');
            if ($set !== null) {
                $this->repo->putBarcodeMap($gtin, $set['set_num'], 'upcitemdb');
                return $set + ['status' => 'found', 'match_source' => 'upcitemdb', 'upc_title' => $title];
            }
        }
        return [
            'status' => 'not_found',
            'upc_title' => $title,
            'message' => 'Found a listing but no set number in it. Type the set number printed on the box.',
        ];
    }

    /** Cached set details, or null for a confirmed miss. */
    public function setDetails(string $setNum)
    {
        $c = $this->repo->setCache($setNum);
        if ($c) {
            if ((int)$c['found'] !== 1) {
                return null;
            }
            return $this->shape($c);
        }
        $r = $this->sets->lookupSet($setNum);
        if (!$r['found']) {
            $this->repo->putSetCache($setNum, ['found' => false, 'raw_json' => $r['raw_json']]);
            return null;
        }
        list($theme, $sub, $themeOk) = $this->themeNames($r['theme_id']);
        $row = $r + ['theme' => $theme, 'subtheme' => $sub];
        if ($themeOk) { // otherwise fetch again next time, so the theme fills in
            $this->repo->putSetCache($setNum, $row);
            if ($r['set_num'] !== $setNum) {
                $this->repo->putSetCache($r['set_num'], $row);
            }
        }
        return $this->shape($row);
    }

    private function shape(array $r): array
    {
        return [
            'set_num' => (string)$r['set_num'],
            'name' => $r['name'],
            'year' => $r['year'] !== null ? (int)$r['year'] : null,
            'theme' => $r['theme'] ?? null,
            'subtheme' => $r['subtheme'] ?? null,
            'num_parts' => $r['num_parts'] !== null ? (int)$r['num_parts'] : null,
            'image_url' => $r['image_url'] ?? null,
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
                $t = $this->repo->theme($id);
                if (!$t) {
                    $f = $this->sets->theme($id);
                    $this->repo->putTheme($f['id'], $f['name'], $f['parent_id']);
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
