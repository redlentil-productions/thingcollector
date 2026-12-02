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
            Photos::sweep(Database::connection()); // photos kept with it go too
            tc_respond(['ok' => true]);

        case 'assign':
            // Tell the app what a staged item really is: an identifier to look up (for a
            // barcode this is remembered, so the next one resolves instantly), or a name
            // typed by hand, for kinds filled in by hand or a LEGO set Rebrickable doesn't know.
            tc_require_method('POST');
            $in = tc_body();
            $item = $openItem($in['item_id'] ?? null);
            $id = (int)$item['id'];
            $def = Kinds::get($repo->kind());
            $words = $def['words'];
            $lookup = tc_source($repo);
            $name = tc_text($in['name'] ?? '', 200);
            $creator = tc_text($in['creator'] ?? '', 200);
            $year = isset($in['year']) ? (int)$in['year'] : 0;
            $year = ($year >= $def['year_min'] && $year <= 2100) ? $year : null;
            $typed = tc_text($in['identifier'] ?? '', 40);
            // Named without typing a number: if what was captured was itself an identifier
            // (an ISBN or set number the source didn't know), keep it on the card.
            if ($typed === '' && $item['input_type'] === 'identifier' && strpos((string)$item['item_key'], 'manual:') !== 0) {
                $typed = (string)$item['item_key'];
            }

            $rec = null;
            $identifier = null;
            if ($typed !== '' && $def['source'] !== null) {
                $c = $lookup->classify($typed);
                if ($c === null || $c['type'] !== 'identifier') {
                    tc_fail($words['bad_identifier'], 400);
                }
                $identifier = $c['key'];
                try {
                    $rec = $lookup->record($identifier);
                } catch (UpstreamException $e) {
                    tc_fail($e->getMessage(), 502, $e);
                }
            } elseif (!$def['manual']) {
                tc_fail($words['bad_identifier'], 400);
            }

            if ($rec !== null) {
                $matchSource = 'user';
            } else {
                if ($name === '') {
                    $msg = $identifier !== null
                        ? str_replace('{id}', (string)Kinds::displayId($def['kind'], $identifier), $words['not_in_source'])
                        : $words['no_lookup'];
                    $repo->resolveStaged($id, ['status' => 'not_found', 'upc_title' => $item['upc_title'], 'message' => $msg,
                        'match_source' => $item['match_source'], 'details' => InventoryRepository::details($item['details'])]);
                    tc_respond(['ok' => true, 'needs_name' => true] + tc_staged_out($repo->staged($id), $repo));
                }
                // Details already on the staged card (read from a photo) stay with it.
                $rec = ['identifier' => $identifier, 'title' => $name, 'creator' => $creator !== '' ? $creator : null,
                        'year' => $year, 'details' => $identifier === null ? InventoryRepository::details($item['details']) : [],
                        'image_url' => $identifier === null ? $item['image_url'] : null];
                $matchSource = 'manual';
            }

            if ($identifier !== null) {
                // Learn the barcode either way, so the next one with it resolves instantly.
                if ($item['input_type'] === 'barcode' && Capture::checksumOk($item['item_key'])) {
                    $repo->putBarcodeMap($item['item_key'], $repo->kind(), $identifier, 'user');
                }
                // Already in this batch under another code: keep one row. It may be the same
                // thing, so don't guess at copies; the + button is there for a second one.
                $other = $repo->foundStagedByIdentifier((int)$item['session_id'], $rec['identifier'], $id);
                if ($other) {
                    $repo->deleteStaged($id);
                    tc_respond(array_merge(tc_staged_out($repo->staged((int)$other['id']), $repo),
                        ['ok' => true, 'merged_into' => (int)$other['id'], 'removed_item_id' => $id]));
                }
            }

            $repo->resolveStaged($id, $rec + ['status' => 'found', 'match_source' => $matchSource, 'upc_title' => $item['upc_title']]);
            $owned = !empty($rec['identifier']) ? $repo->ownedItem($rec['identifier']) : null;
            $repo->setStagedQty($id, $owned ? 0 : max(1, (int)$item['qty']));
            tc_respond(['ok' => true] + tc_staged_out($repo->staged($id), $repo));

        case 'search':
            // Albums matching typed words, for kinds that offer text search (music).
            $lookup = tc_source($repo);
            if (!($lookup instanceof MusicSource)) {
                tc_fail('This collection can\'t be searched by name.', 400);
            }
            $q = tc_text($_GET['q'] ?? '', 200);
            if (!MusicBrainzClient::words($q)) {
                tc_fail('Type some words from the album or artist.', 400);
            }
            try {
                $albums = $lookup->searchAlbums($q);
            } catch (UpstreamException $e) {
                tc_fail($e->getMessage(), 502, $e);
            }
            tc_respond(['ok' => true, 'albums' => $albums]);

        case 'releases':
            // Every release that shares a staged record's barcode (or of the album picked from a
            // search), likeliest first, so the person can pick another. Served from the cache.
            $item = $openItem($_GET['item_id'] ?? null);
            $lookup = tc_source($repo);
            $key = (string)$item['item_key'];
            if (!($lookup instanceof MusicSource) || ($item['input_type'] !== 'barcode' && strncmp($key, 'group:', 6) !== 0)) {
                tc_fail('Only scanned or searched music has other releases to choose from.', 400);
            }
            try {
                $list = $lookup->releasesFor($key);
            } catch (UpstreamException $e) {
                tc_fail($e->getMessage(), 502, $e);
            }
            tc_respond(['ok' => true, 'releases' => array_map(function ($r) {
                return [
                    'identifier' => $r['identifier'], 'title' => $r['title'], 'creator' => $r['creator'],
                    'date' => $r['date'] ?? null, 'country' => $r['details']['country'] ?? null,
                    'label' => $r['details']['label'] ?? null, 'catalog_no' => $r['details']['catalog_no'] ?? null,
                    'format' => $r['details']['format'] ?? null, 'tracks' => $r['details']['tracks'] ?? null,
                ];
            }, $list)]);

        case 'add_manual':
            // A card typed in by hand, for kinds that allow it. It has no identifier, so
            // it always becomes a new card.
            tc_require_method('POST');
            $in = tc_body();
            $sid = tc_id($in['session_id'] ?? null);
            if ($sid === null || !$repo->openSession($sid)) {
                tc_fail('That batch is closed. Reload to start a new one.', 404);
            }
            $def = Kinds::get($repo->kind());
            if (!$def['manual']) {
                tc_fail('Things of this kind are found by lookup, not typed in.', 400);
            }
            if ($repo->countStaged($sid) >= TC_SESSION_ITEM_LIMIT) {
                tc_fail('This batch is full (' . TC_SESSION_ITEM_LIMIT . ' items). Commit it and start another.', 409);
            }
            $title = tc_text($in['title'] ?? '', 200);
            if ($title === '') {
                tc_fail('Give it a name.', 400);
            }
            $creator = tc_text($in['creator'] ?? '', 200);
            $year = isset($in['year']) ? (int)$in['year'] : 0;
            $qty = max(1, min(99, isset($in['qty']) ? (int)$in['qty'] : 1));
            $id = $repo->insertStaged($sid, $title, 'identifier', 'manual:' . bin2hex(random_bytes(8)), 'typed', 'pending', $qty);
            $repo->resolveStaged($id, [
                'status' => 'found', 'match_source' => 'manual', 'identifier' => null, 'title' => $title,
                'creator' => $creator !== '' ? $creator : null,
                'year' => ($year >= $def['year_min'] && $year <= 2100) ? $year : null, 'details' => [],
            ]);
            tc_respond(['ok' => true] + tc_staged_out($repo->staged($id), $repo));

        case 'add_photo':
            // A photo of a label (paint can lid ...), read by LabelReader into a staged card.
            // If the label's barcode was scanned into this batch already, that card is filled in.
            // photo_identify kinds (Anything else) send up to Kinds::PHOTO_MAX photos of the thing itself.
            tc_require_method('POST');
            $in = tc_body();
            $sid = tc_id($in['session_id'] ?? null);
            if ($sid === null || !$repo->openSession($sid)) {
                tc_fail('That batch is closed. Reload to start a new one.', 404);
            }
            $def = Kinds::get($repo->kind());
            if (!$def['photo_read']) {
                tc_fail('Reading photos isn\'t turned on for ' . $def['words']['many'] . '.', 400);
            }
            $db = Database::connection();
            $bill = new PhotoBilling($db, (int)$ctx['user_id'], (string)$ctx['email']);
            try {
                LookupLimits::checkBlocked($db, (int)$ctx['user_id'], time());
                $payer = $bill->payer();
            } catch (UpstreamException $e) {
                tc_fail($e->getMessage(), 402, null, ['photo' => $bill->availability()]);
            }
            if ($repo->countStaged($sid) >= TC_SESSION_ITEM_LIMIT) {
                tc_fail('This batch is full (' . TC_SESSION_ITEM_LIMIT . ' items). Commit it and start another.', 409);
            }
            $sent = isset($in['images']) && is_array($in['images']) ? array_values($in['images']) : [$in['image'] ?? ''];
            $max = $def['photo_identify'] ? Kinds::PHOTO_MAX : 1;
            if (count($sent) > $max) {
                tc_fail($max === 1 ? 'Send one photo of the label.' : 'Send at most ' . $max . ' photos of one thing.', 400);
            }
            $photos = [];
            foreach ($sent as $data) {
                $data = is_string($data) ? $data : '';
                if (strncmp($data, 'data:', 5) === 0) {
                    $data = substr($data, (int)strpos($data, ',') + 1);
                }
                $bytes = base64_decode($data, true);
                if ($bytes === false || $bytes === '') {
                    tc_fail('No photo came through. Try again.', 400);
                }
                $photos[] = $bytes;
            }
            $collection = '';
            if ($def['photo_identify']) {
                $st = $db->prepare('SELECT name FROM collections WHERE id = :c');
                $st->execute([':c' => (int)$ctx['collection_id']]);
                $collection = (string)$st->fetchColumn();
            }
            // The site's key read free (a private copy, or an admin) is capped per day.
            $reader = new LabelReader();
            $hold = null;
            try {
                if ($payer['mode'] === 'site' && !$bill->isAdmin()) {
                    LookupLimits::spendPhoto($db, (int)$ctx['user_id'], time());
                }
                $hold = $bill->hold($payer['mode'], (int)$ctx['collection_id'], count($photos), $def['photo_identify']);
                $r = $reader->read($photos, $def, $payer['key'], $collection);
            } catch (ContentBlockedException $e) {
                // Not charged, nothing kept; counted toward the day's pause, and logged for the site owner.
                $bill->settle($hold, $reader->lastUsage, false, 'Blocked (' . $e->category . '): not charged');
                LookupLimits::noteBlocked($db, (int)$ctx['user_id'], time());
                error_log('[ThingCollector] blocked photo: user ' . (int)$ctx['user_id'] . ', collection ' . (int)$ctx['collection_id'] . ', ' . $e->category);
                tc_fail($e->getMessage(), 422, null, ['blocked' => $e->category, 'photo' => $bill->availability()]);
            } catch (UpstreamException $e) {
                if ($hold !== null) {
                    $bill->settle($hold, $reader->lastUsage, false); // an unusable answer is on the site
                }
                tc_fail($e->getMessage(), 502, $e, ['photo' => $bill->availability()]);
            }
            $readable = $r['title'] !== '' || $r['details'] !== [] || $r['notes'] !== '';
            $charged = $bill->settle($hold, $reader->lastUsage, $readable);

            // The code under the label's barcode, if it reads like one this kind keeps.
            $c = $r['code'] !== '' ? tc_source($repo)->classify($r['code']) : null;
            $c = ($c !== null && $c['type'] === 'barcode') ? $c : null;
            $existing = $c ? $repo->activeStagedByKey($sid, $c['key']) : null;
            if ($existing) {
                $id = (int)$existing['id'];
            } elseif ($c) {
                $id = $repo->insertStaged($sid, $r['code'], 'barcode', $c['key'], 'typed', 'pending', 1);
            } else {
                $id = $repo->insertStaged($sid, $r['title'] !== '' ? $r['title'] : 'Photo', 'identifier',
                    'manual:' . bin2hex(random_bytes(8)), 'typed', 'pending', 1);
            }
            // Keep the photos with the card if asked (on by default in the page). Only photos
            // that passed the content check get this far; a blocked one is never written.
            $kept = ['ids' => [], 'note' => null];
            if (!empty($in['keep'])) {
                $kept = Photos::keep($db, (int)$ctx['collection_id'], (int)$ctx['user_id'], $id, $photos);
            }
            $found = $r['title'] !== '';
            $details = $r['details'];
            if ($r['notes'] !== '') {
                // Staged only: becomes the card's notes when the batch is added (commitSession).
                $details[InventoryRepository::STAGED_NOTES] = $r['notes'];
            }
            if ($r['confidence'] !== '') {
                $details[InventoryRepository::STAGED_CONFIDENCE] = $r['confidence'];
            }
            $repo->resolveStaged($id, [
                'status' => $found ? 'found' : 'not_found', 'match_source' => 'photo', 'identifier' => null,
                'title' => $found ? $r['title'] : null, 'creator' => $r['creator'] !== '' ? $r['creator'] : null,
                'year' => $r['year'], 'details' => $details,
                'image_url' => $kept['ids'] ? Photos::url($kept['ids'][0]) : ($existing['image_url'] ?? null),
                'message' => $found ? null : ($def['photo_identify']
                    ? 'Couldn\'t tell what that is. Give it a ' . strtolower((string)$def['words']['title']) . ' to keep it.'
                    : 'Couldn\'t read a ' . strtolower((string)$def['words']['title']) . ' on that label. Type it in to keep the rest.'),
            ]);
            tc_respond(['ok' => true, 'merged' => (bool)$existing, 'paid_by' => $payer['mode'], 'charged_micros' => $charged,
                'kept' => count($kept['ids']), 'kept_note' => $kept['note'],
                'photo' => $bill->availability()] + tc_staged_out($repo->staged($id), $repo));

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
                if ($loc === null || !tc_can_use_location($ctx, $loc)) {
                    tc_fail('That location doesn\'t exist, or isn\'t shared with you.', 400);
                }
            }
            try {
                $result = $repo->commitSession($sid, $loc);
            } catch (Throwable $e) {
                tc_fail('Commit failed and was rolled back. Nothing was saved.', 500, $e);
            }
            Photos::sweep(Database::connection()); // photos of rows that weren't added
            tc_respond(['ok' => true] + $result);

        case 'discard':
            tc_require_method('POST');
            $in = tc_body();
            $sid = tc_id($in['session_id'] ?? null);
            if ($sid === null || !$repo->discardSession($sid)) {
                tc_fail('That batch is closed.', 404);
            }
            Photos::sweep(Database::connection());
            tc_respond(['ok' => true]);

        default:
            tc_fail('Unknown action.', 404);
    }
} catch (Throwable $e) {
    tc_fail('Something went wrong.', 500, $e);
}
