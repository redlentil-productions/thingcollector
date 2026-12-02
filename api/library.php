<?php
/** Reading a collection's catalog, and changing the things in it. (Locations: api/places.php.) */
require __DIR__ . '/bootstrap.php';


$action = $_GET['action'] ?? '';

try {
    $ctx = tc_require_auth();
    $repo = tc_repo($ctx);

    switch ($action) {
        case 'items':
            $loc = (string)($_GET['location'] ?? 'all');
            $filters = [];
            foreach ((array)($_GET['f'] ?? []) as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $filters[$k] = tc_text($v, 120);
                }
            }
            $q = tc_text($_GET['q'] ?? '', 100);
            $sort = (string)($_GET['sort'] ?? 'recent');
            $offset = max(0, (int)($_GET['offset'] ?? 0));
            $res = $repo->listItems($loc, $filters, $q, $sort, $offset);
            $res['items'] = array_map('tc_catalog_out', $res['items']);
            tc_respond(['ok' => true] + $res);

        case 'locations':
            // The collection's filter values and totals. (The places themselves come from api/places.php.)
            tc_respond([
                'ok' => true,
                'filters' => (object)$repo->filterValues(),
                'totals' => $repo->totals(),
            ]);

        case 'update_item':
            tc_require_method('POST');
            $in = tc_body();
            $id = tc_id($in['item_id'] ?? null);
            $current = $id !== null ? $repo->getItem($id) : null;
            if (!$current) {
                tc_fail('That isn\'t in the inventory.', 404);
            }
            $f = [];
            if (array_key_exists('quantity', $in)) {
                $q = (int)$in['quantity'];
                if ($q < 0 || $q > 999) {
                    tc_fail('Quantity must be 0 to 999.', 400);
                }
                $f['quantity'] = $q;
            }
            if (array_key_exists('location_id', $in)) {
                if ($in['location_id'] === null || $in['location_id'] === '') {
                    $f['location_id'] = null;
                } else {
                    $loc = tc_id($in['location_id']);
                    // Any place this person can use, or where it already is (a place they can't see).
                    if ($loc === null || ($loc !== (int)$current['location_id'] && !tc_can_use_location($ctx, $loc))) {
                        tc_fail('That location doesn\'t exist, or isn\'t shared with you.', 400);
                    }
                    $f['location_id'] = $loc;
                }
            }
            if (array_key_exists('condition', $in)) {
                $cond = is_string($in['condition']) ? $in['condition'] : '';
                if (!in_array($cond, Kinds::conditions($current['kind']), true)) {
                    tc_fail('Unknown condition.', 400);
                }
                $f['condition'] = $cond;
            }
            if (array_key_exists('notes', $in)) {
                $n = tc_text($in['notes'], 1000);
                $f['notes'] = $n !== '' ? $n : null;
            }
            if (array_key_exists('title', $in)) {
                $n = tc_text($in['title'], 200);
                if ($n === '') {
                    tc_fail('Name can\'t be empty.', 400);
                }
                $f['title'] = $n;
            }
            // Hand-filled cards only: a looked-up card keeps what the lookup said.
            $handFilled = Kinds::get($current['kind'])['manual'] && ($current['identifier'] ?? null) === null;
            if (array_key_exists('creator', $in) && $handFilled) {
                $n = tc_text($in['creator'], 200);
                $f['creator'] = $n !== '' ? $n : null;
            }
            if (array_key_exists('year', $in) && $handFilled) {
                $y = $in['year'] === null || $in['year'] === '' ? null : (int)$in['year'];
                if ($y !== null && ($y < Kinds::get($current['kind'])['year_min'] || $y > 2100)) {
                    tc_fail('That year doesn\'t look right.', 400);
                }
                $f['year'] = $y;
            }
            // A hand-filled card's own fields (sheen, room ...). Fields not sent keep their value.
            if (isset($in['details']) && is_array($in['details']) && $handFilled) {
                $details = InventoryRepository::details($current['details'] ?? null);
                foreach (Kinds::fields($current['kind']) as $key => $field) {
                    if (!array_key_exists($key, $in['details'])) {
                        continue;
                    }
                    try {
                        $v = Kinds::cleanField($field, $in['details'][$key]);
                    } catch (InvalidArgumentException $e) {
                        tc_fail($e->getMessage(), 400);
                    }
                    if ($v === null) {
                        unset($details[$key]);
                    } else {
                        $details[$key] = $v;
                    }
                }
                $f['details'] = $details;
            }
            $repo->updateItem($id, $f);
            tc_respond(['ok' => true, 'item' => tc_catalog_out($repo->getItem($id))]);

        case 'delete_item':
            tc_require_method('POST');
            $in = tc_body();
            $id = tc_id($in['item_id'] ?? null);
            if ($id === null || !$repo->deleteItem($id)) {
                tc_fail('That isn\'t in the inventory.', 404);
            }
            Photos::sweep(Database::connection()); // its photos go with it
            tc_respond(['ok' => true]);

        case 'delete_photo':
            // Take one kept photo off a card in this collection.
            tc_require_method('POST');
            $in = tc_body();
            $pid = tc_id($in['photo_id'] ?? null);
            if ($pid === null || !Photos::delete(Database::connection(), $pid, (int)$ctx['collection_id'])) {
                tc_fail('That photo is already gone.', 404);
            }
            $iid = tc_id($in['item_id'] ?? null);
            $item = $iid !== null ? $repo->getItem($iid) : null;
            tc_respond(['ok' => true, 'item' => $item ? tc_catalog_out($item) : null]);

        case 'export':
            // CSV download of the whole inventory. Not JSON, so it doesn't use the helper.
            $export = $repo->export();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $repo->kind() . '-inventory-' . gmdate('Y-m-d') . '.csv"');
            header('Cache-Control: no-store');
            echo tc_csv($export['header'], $export['rows']);
            exit;

        default:
            tc_fail('Unknown action.', 404);
    }
} catch (Throwable $e) {
    tc_fail('Something went wrong.', 500, $e);
}
