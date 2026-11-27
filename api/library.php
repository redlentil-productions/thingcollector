<?php
/** Reading the inventory, plus set and location management. */
require __DIR__ . '/bootstrap.php';

const BRICKSCAN_CONDITIONS = ['', 'sealed', 'built', 'in_bin', 'partial', 'missing'];

$action = $_GET['action'] ?? '';

try {
    $ctx = brickscan_require_auth();
    $repo = brickscan_repo($ctx);

    $locationInput = function (array $in, int $exceptId = 0) use ($repo) {
        $name = brickscan_text($in['name'] ?? '', 200);
        $len = brickscan_strlen($name);
        if ($len < 1 || $len > 60) {
            brickscan_fail('Location names must be 1 to 60 characters.', 400);
        }
        if ($repo->locationNameTaken($name, $exceptId)) {
            brickscan_fail('There is already a location called "' . $name . '".', 409);
        }
        $note = brickscan_text($in['note'] ?? '', 120);
        return [$name, $note !== '' ? $note : null];
    };

    switch ($action) {
        case 'sets':
            $loc = (string)($_GET['location'] ?? 'all');
            $theme = brickscan_text($_GET['theme'] ?? '', 80);
            $q = brickscan_text($_GET['q'] ?? '', 100);
            $sort = (string)($_GET['sort'] ?? 'recent');
            $offset = max(0, (int)($_GET['offset'] ?? 0));
            $res = $repo->listSets($loc, $theme, $q, $sort, $offset);
            foreach ($res['sets'] as &$s) {
                $s['display_num'] = Capture::displayNumber($s['set_num']);
            }
            unset($s);
            brickscan_respond(['ok' => true] + $res);

        case 'locations':
            brickscan_respond([
                'ok' => true,
                'locations' => $repo->locationsWithCounts(),
                'themes' => $repo->themeList(),
                'totals' => $repo->totals(),
            ]);

        case 'update_set':
            brickscan_require_method('POST');
            $in = brickscan_body();
            $id = brickscan_id($in['set_id'] ?? null);
            if ($id === null || !$repo->getSet($id)) {
                brickscan_fail('That set isn\'t in the inventory.', 404);
            }
            $f = [];
            if (array_key_exists('quantity', $in)) {
                $q = (int)$in['quantity'];
                if ($q < 0 || $q > 999) {
                    brickscan_fail('Quantity must be 0 to 999.', 400);
                }
                $f['quantity'] = $q;
            }
            if (array_key_exists('location_id', $in)) {
                if ($in['location_id'] === null || $in['location_id'] === '') {
                    $f['location_id'] = null;
                } else {
                    $loc = brickscan_id($in['location_id']);
                    if ($loc === null || !$repo->locationExists($loc)) {
                        brickscan_fail('That location doesn\'t exist.', 400);
                    }
                    $f['location_id'] = $loc;
                }
            }
            if (array_key_exists('condition', $in)) {
                if (!in_array($in['condition'], BRICKSCAN_CONDITIONS, true)) {
                    brickscan_fail('Unknown condition.', 400);
                }
                $f['condition'] = $in['condition'];
            }
            if (array_key_exists('notes', $in)) {
                $n = brickscan_text($in['notes'], 1000);
                $f['notes'] = $n !== '' ? $n : null;
            }
            if (array_key_exists('name', $in)) {
                $n = brickscan_text($in['name'], 120);
                if ($n === '') {
                    brickscan_fail('Name can\'t be empty.', 400);
                }
                $f['name'] = $n;
            }
            $repo->updateSet($id, $f);
            $s = $repo->getSet($id);
            $s['display_num'] = Capture::displayNumber($s['set_num']);
            brickscan_respond(['ok' => true, 'set' => $s]);

        case 'delete_set':
            brickscan_require_method('POST');
            $in = brickscan_body();
            $id = brickscan_id($in['set_id'] ?? null);
            if ($id === null || !$repo->deleteSet($id)) {
                brickscan_fail('That set isn\'t in the inventory.', 404);
            }
            brickscan_respond(['ok' => true]);

        case 'create_location':
            brickscan_require_method('POST');
            list($name, $note) = $locationInput(brickscan_body());
            brickscan_respond(['ok' => true, 'location_id' => $repo->createLocation($name, $note)]);

        case 'update_location':
            brickscan_require_method('POST');
            $in = brickscan_body();
            $id = brickscan_id($in['location_id'] ?? null);
            if ($id === null || !$repo->locationExists($id)) {
                brickscan_fail('That location doesn\'t exist.', 404);
            }
            list($name, $note) = $locationInput($in, $id);
            $repo->updateLocation($id, $name, $note);
            brickscan_respond(['ok' => true]);

        case 'delete_location':
            brickscan_require_method('POST');
            $in = brickscan_body();
            $id = brickscan_id($in['location_id'] ?? null);
            if ($id === null || !$repo->locationExists($id)) {
                brickscan_fail('That location doesn\'t exist.', 404);
            }
            brickscan_respond(['ok' => true, 'unassigned' => $repo->deleteLocation($id)]);

        case 'export':
            // CSV download of the whole inventory. Not JSON, so it doesn't use the helper.
            $rows = $repo->exportRows();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="lego-inventory-' . gmdate('Y-m-d') . '.csv"');
            header('Cache-Control: no-store');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads UTF-8 names correctly
            fputcsv($out, ['Set number', 'Name', 'Year', 'Theme', 'Subtheme', 'Pieces', 'Quantity', 'Location', 'Condition', 'Notes', 'Barcode', 'Added']);
            foreach ($rows as $r) {
                $vals = array_values($r);
                // Keep spreadsheet apps from treating a leading = + - @ as a formula.
                foreach ($vals as &$v) {
                    if (is_string($v) && $v !== '' && strpos('=+-@', $v[0]) !== false) {
                        $v = "'" . $v;
                    }
                }
                unset($v);
                fputcsv($out, $vals);
            }
            fclose($out);
            exit;

        default:
            brickscan_fail('Unknown action.', 404);
    }
} catch (Throwable $e) {
    brickscan_fail('Something went wrong.', 500, $e);
}
