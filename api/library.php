<?php
/** Reading the catalog, plus item and location management. */
require __DIR__ . '/bootstrap.php';


$action = $_GET['action'] ?? '';

try {
    $ctx = tc_require_auth();
    $repo = tc_repo($ctx);

    $locationInput = function (array $in, int $exceptId = 0) use ($repo) {
        $name = tc_text($in['name'] ?? '', 200);
        $len = tc_strlen($name);
        if ($len < 1 || $len > 60) {
            tc_fail('Location names must be 1 to 60 characters.', 400);
        }
        if ($repo->locationNameTaken($name, $exceptId)) {
            tc_fail('There is already a location called "' . $name . '".', 409);
        }
        $note = tc_text($in['note'] ?? '', 120);
        return [$name, $note !== '' ? $note : null];
    };

    // Locations are shared by all of the owner's collections, so people a collection is
    // shared with can add and use them, but only the owner renames or deletes them.
    $ownerOnly = function () use ($ctx) {
        if ($ctx['role'] !== 'owner') {
            tc_fail('Only the collection\'s owner can rename or delete locations.', 403);
        }
    };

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
            tc_respond([
                'ok' => true,
                'locations' => $repo->locationsWithCounts(),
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
                    if ($loc === null || !$repo->locationExists($loc)) {
                        tc_fail('That location doesn\'t exist.', 400);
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
            $repo->updateItem($id, $f);
            tc_respond(['ok' => true, 'item' => tc_catalog_out($repo->getItem($id))]);

        case 'delete_item':
            tc_require_method('POST');
            $in = tc_body();
            $id = tc_id($in['item_id'] ?? null);
            if ($id === null || !$repo->deleteItem($id)) {
                tc_fail('That isn\'t in the inventory.', 404);
            }
            tc_respond(['ok' => true]);

        case 'create_location':
            tc_require_method('POST');
            list($name, $note) = $locationInput(tc_body());
            tc_respond(['ok' => true, 'location_id' => $repo->createLocation($name, $note)]);

        case 'update_location':
            tc_require_method('POST');
            $ownerOnly();
            $in = tc_body();
            $id = tc_id($in['location_id'] ?? null);
            if ($id === null || !$repo->locationExists($id)) {
                tc_fail('That location doesn\'t exist.', 404);
            }
            list($name, $note) = $locationInput($in, $id);
            $repo->updateLocation($id, $name, $note);
            tc_respond(['ok' => true]);

        case 'delete_location':
            tc_require_method('POST');
            $ownerOnly();
            $in = tc_body();
            $id = tc_id($in['location_id'] ?? null);
            if ($id === null || !$repo->locationExists($id)) {
                tc_fail('That location doesn\'t exist.', 404);
            }
            tc_respond(['ok' => true, 'unassigned' => $repo->deleteLocation($id)]);

        case 'export':
            // CSV download of the whole inventory. Not JSON, so it doesn't use the helper.
            $export = $repo->export();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $repo->kind() . '-inventory-' . gmdate('Y-m-d') . '.csv"');
            header('Cache-Control: no-store');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads UTF-8 names correctly
            fputcsv($out, $export['header'], ',', '"', '\\');
            foreach ($export['rows'] as $vals) {
                // Keep spreadsheet apps from treating a leading = + - @ as a formula.
                foreach ($vals as &$v) {
                    if (is_string($v) && $v !== '' && strpos('=+-@', $v[0]) !== false) {
                        $v = "'" . $v;
                    }
                }
                unset($v);
                fputcsv($out, $vals, ',', '"', '\\');
            }
            fclose($out);
            exit;

        default:
            tc_fail('Unknown action.', 404);
    }
} catch (Throwable $e) {
    tc_fail('Something went wrong.', 500, $e);
}
