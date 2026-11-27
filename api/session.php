<?php
/** Capture-batch lifecycle: start, items, edit staged items, commit, discard. */
require __DIR__ . '/bootstrap.php';

$action = $_GET['action'] ?? '';

try {
    $ctx = brickscan_require_auth();
    $repo = brickscan_repo($ctx);

    /** Load a staged item that belongs to an open batch, or fail with 404. */
    $openItem = function ($itemId) use ($repo) {
        $id = brickscan_id($itemId);
        if ($id === null) {
            brickscan_fail('item_id is required.', 400);
        }
        $item = $repo->item($id);
        if (!$item || !$repo->openSession((int)$item['session_id'])) {
            brickscan_fail('That item is gone, or its batch was already committed.', 404);
        }
        return $item;
    };

    switch ($action) {
        case 'start':
            brickscan_require_method('POST');
            $in = brickscan_body();
            $label = brickscan_text($in['device_label'] ?? '', 120);
            $id = $repo->startSession($label !== '' ? $label : null);
            brickscan_respond(['ok' => true, 'session_id' => $id]);

        case 'items':
            $sid = brickscan_id($_GET['session_id'] ?? null);
            if ($sid === null) {
                brickscan_fail('session_id is required.', 400);
            }
            if (!$repo->openSession($sid)) {
                brickscan_fail('That batch is closed.', 404);
            }
            $items = array_map(function ($r) use ($repo) {
                return brickscan_item_out($r, $repo);
            }, $repo->sessionItems($sid));
            brickscan_respond(['ok' => true, 'items' => $items]);

        case 'set_qty':
            brickscan_require_method('POST');
            $in = brickscan_body();
            $item = $openItem($in['item_id'] ?? null);
            $qty = isset($in['qty']) ? (int)$in['qty'] : -1;
            if ($qty < 0 || $qty > 99) {
                brickscan_fail('qty must be 0 to 99.', 400);
            }
            $repo->setItemQty((int)$item['id'], $qty);
            brickscan_respond(['ok' => true] + brickscan_item_out($repo->item((int)$item['id']), $repo));

        case 'remove_item':
            brickscan_require_method('POST');
            $in = brickscan_body();
            $item = $openItem($in['item_id'] ?? null);
            $repo->deleteItem((int)$item['id']);
            brickscan_respond(['ok' => true]);

        case 'assign':
            // Tell the app which set a staged item really is. For a barcode this is
            // remembered, so the next box with that barcode resolves instantly.
            brickscan_require_method('POST');
            $in = brickscan_body();
            $item = $openItem($in['item_id'] ?? null);
            $c = Capture::classify(brickscan_text($in['set_num'] ?? '', 20));
            if ($c === null || $c['kind'] !== 'set') {
                brickscan_fail('Enter a set number like 75347 or 6876-1.', 400);
            }
            $id = (int)$item['id'];
            try {
                $set = brickscan_resolver($repo)->setDetails($c['key']);
            } catch (UpstreamException $e) {
                brickscan_fail($e->getMessage(), 502, $e);
            }

            if ($set === null) {
                $name = brickscan_text($in['name'] ?? '', 120);
                if ($name === '') {
                    $repo->resolveItem($id, ['status' => 'not_found', 'upc_title' => $item['upc_title'],
                        'message' => 'Set ' . Capture::displayNumber($c['key']) . ' isn\'t in Rebrickable. Add a name to keep it anyway.']);
                    brickscan_respond(['ok' => true, 'needs_name' => true] + brickscan_item_out($repo->item($id), $repo));
                }
                $year = isset($in['year']) ? (int)$in['year'] : 0;
                $set = ['set_num' => $c['key'], 'name' => $name, 'year' => ($year >= 1949 && $year <= 2100) ? $year : null];
                $matchSource = 'manual';
            } else {
                $matchSource = 'user';
            }

            // Learn the barcode either way, so the next box with it resolves instantly.
            if ($item['kind'] === 'barcode' && Capture::checksumOk($item['item_key'])) {
                $repo->putBarcodeMap($item['item_key'], $set['set_num'], 'user');
            }

            // Already in this batch under another code: keep one row. It may be the same
            // box, so don't guess at copies; the + button is there for a second one.
            $other = $repo->foundItemBySetNum((int)$item['session_id'], $set['set_num'], $id);
            if ($other) {
                $repo->deleteItem($id);
                brickscan_respond(array_merge(brickscan_item_out($repo->item((int)$other['id']), $repo),
                    ['ok' => true, 'merged_into' => (int)$other['id'], 'removed_item_id' => $id]));
            }

            $repo->resolveItem($id, $set + ['status' => 'found', 'match_source' => $matchSource, 'upc_title' => $item['upc_title']]);
            $owned = $repo->ownedSet($set['set_num']);
            $repo->setItemQty($id, $owned ? 0 : max(1, (int)$item['qty']));
            brickscan_respond(['ok' => true] + brickscan_item_out($repo->item($id), $repo));

        case 'commit':
            brickscan_require_method('POST');
            $in = brickscan_body();
            $sid = brickscan_id($in['session_id'] ?? null);
            if ($sid === null) {
                brickscan_fail('session_id is required.', 400);
            }
            if (!$repo->openSession($sid)) {
                brickscan_fail('That batch is closed or was already committed.', 404);
            }
            $loc = null;
            if (isset($in['location_id']) && $in['location_id'] !== null && $in['location_id'] !== '') {
                $loc = brickscan_id($in['location_id']);
                if ($loc === null || !$repo->locationExists($loc)) {
                    brickscan_fail('That location doesn\'t exist.', 400);
                }
            }
            try {
                $result = $repo->commitSession($sid, $loc);
            } catch (Throwable $e) {
                brickscan_fail('Commit failed and was rolled back. Nothing was saved.', 500, $e);
            }
            brickscan_respond(['ok' => true] + $result);

        case 'discard':
            brickscan_require_method('POST');
            $in = brickscan_body();
            $sid = brickscan_id($in['session_id'] ?? null);
            if ($sid === null || !$repo->discardSession($sid)) {
                brickscan_fail('That batch is closed.', 404);
            }
            brickscan_respond(['ok' => true]);

        default:
            brickscan_fail('Unknown action.', 404);
    }
} catch (Throwable $e) {
    brickscan_fail('Something went wrong.', 500, $e);
}
