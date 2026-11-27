<?php
/** Capture-batch lifecycle: start, items, edit staged items, commit, discard. */
require __DIR__ . '/bootstrap.php';

$action = $_GET['action'] ?? '';

try {
    $ctx = tc_require_auth();
    $repo = tc_repo($ctx);

    /** Load a staged item that belongs to an open batch, or fail with 404. */
    $openItem = function ($itemId) use ($repo) {
        $id = tc_id($itemId);
        if ($id === null) {
            tc_fail('item_id is required.', 400);
        }
        $item = $repo->staged($id);
        if (!$item || !$repo->openSession((int)$item['session_id'])) {
            tc_fail('That item is gone, or its batch was already committed.', 404);
        }
        return $item;
    };

    switch ($action) {
        case 'start':
            tc_require_method('POST');
            $in = tc_body();
            $label = tc_text($in['device_label'] ?? '', 120);
            $id = $repo->startSession($label !== '' ? $label : null);
            tc_respond(['ok' => true, 'session_id' => $id]);

        case 'items':
            $sid = tc_id($_GET['session_id'] ?? null);
            if ($sid === null) {
                tc_fail('session_id is required.', 400);
            }
            if (!$repo->openSession($sid)) {
                tc_fail('That batch is closed.', 404);
            }
            $items = array_map(function ($r) use ($repo) {
                return tc_staged_out($r, $repo);
            }, $repo->sessionStaged($sid));
            tc_respond(['ok' => true, 'items' => $items]);

        case 'set_qty':
            tc_require_method('POST');
            $in = tc_body();
            $item = $openItem($in['item_id'] ?? null);
            $qty = isset($in['qty']) ? (int)$in['qty'] : -1;
            if ($qty < 0 || $qty > 99) {
                tc_fail('qty must be 0 to 99.', 400);
            }
            $repo->setStagedQty((int)$item['id'], $qty);
            tc_respond(['ok' => true] + tc_staged_out($repo->staged((int)$item['id']), $repo));

        case 'remove_item':
            tc_require_method('POST');
            $in = tc_body();
            $item = $openItem($in['item_id'] ?? null);
            $repo->deleteStaged((int)$item['id']);
            tc_respond(['ok' => true]);

        case 'assign':
            // Tell the app which set a staged item really is. For a barcode this is
            // remembered, so the next box with that barcode resolves instantly.
            tc_require_method('POST');
            $in = tc_body();
            $item = $openItem($in['item_id'] ?? null);
            $c = Capture::classify(tc_text($in['identifier'] ?? '', 20));
            if ($c === null || $c['type'] !== 'identifier') {
                tc_fail('Enter a set number like 75347 or 6876-1.', 400);
            }
            $id = (int)$item['id'];
            try {
                $set = tc_resolver($repo)->record($c['key']);
            } catch (UpstreamException $e) {
                tc_fail($e->getMessage(), 502, $e);
            }

            if ($set === null) {
                $name = tc_text($in['name'] ?? '', 120);
                if ($name === '') {
                    $repo->resolveStaged($id, ['status' => 'not_found', 'upc_title' => $item['upc_title'],
                        'message' => 'Set ' . Capture::displayNumber($c['key']) . ' isn\'t in Rebrickable. Add a name to keep it anyway.']);
                    tc_respond(['ok' => true, 'needs_name' => true] + tc_staged_out($repo->staged($id), $repo));
                }
                $year = isset($in['year']) ? (int)$in['year'] : 0;
                $set = ['identifier' => $c['key'], 'title' => $name, 'year' => ($year >= 1949 && $year <= 2100) ? $year : null, 'details' => []];
                $matchSource = 'manual';
            } else {
                $matchSource = 'user';
            }

            // Learn the barcode either way, so the next box with it resolves instantly.
            if ($item['input_type'] === 'barcode' && Capture::checksumOk($item['item_key'])) {
                $repo->putBarcodeMap($item['item_key'], $repo->kind(), $set['identifier'], 'user');
            }

            // Already in this batch under another code: keep one row. It may be the same
            // box, so don't guess at copies; the + button is there for a second one.
            $other = $repo->foundStagedByIdentifier((int)$item['session_id'], $set['identifier'], $id);
            if ($other) {
                $repo->deleteStaged($id);
                tc_respond(array_merge(tc_staged_out($repo->staged((int)$other['id']), $repo),
                    ['ok' => true, 'merged_into' => (int)$other['id'], 'removed_item_id' => $id]));
            }

            $repo->resolveStaged($id, $set + ['status' => 'found', 'match_source' => $matchSource, 'upc_title' => $item['upc_title']]);
            $owned = $repo->ownedItem($set['identifier']);
            $repo->setStagedQty($id, $owned ? 0 : max(1, (int)$item['qty']));
            tc_respond(['ok' => true] + tc_staged_out($repo->staged($id), $repo));

        case 'commit':
            tc_require_method('POST');
            $in = tc_body();
            $sid = tc_id($in['session_id'] ?? null);
            if ($sid === null) {
                tc_fail('session_id is required.', 400);
            }
            if (!$repo->openSession($sid)) {
                tc_fail('That batch is closed or was already committed.', 404);
            }
            $loc = null;
            if (isset($in['location_id']) && $in['location_id'] !== null && $in['location_id'] !== '') {
                $loc = tc_id($in['location_id']);
                if ($loc === null || !$repo->locationExists($loc)) {
                    tc_fail('That location doesn\'t exist.', 400);
                }
            }
            try {
                $result = $repo->commitSession($sid, $loc);
            } catch (Throwable $e) {
                tc_fail('Commit failed and was rolled back. Nothing was saved.', 500, $e);
            }
            tc_respond(['ok' => true] + $result);

        case 'discard':
            tc_require_method('POST');
            $in = tc_body();
            $sid = tc_id($in['session_id'] ?? null);
            if ($sid === null || !$repo->discardSession($sid)) {
                tc_fail('That batch is closed.', 404);
            }
            tc_respond(['ok' => true]);

        default:
            tc_fail('Unknown action.', 404);
    }
} catch (Throwable $e) {
    tc_fail('Something went wrong.', 500, $e);
}
