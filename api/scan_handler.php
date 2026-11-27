<?php
/**
 * Capture endpoint: one call per scanned or typed value.
 * Order: validate, de-duplicate, check caches, call outside APIs, stage, respond.
 */
require __DIR__ . '/bootstrap.php';

tc_require_method('POST');
$in = tc_body();

$sessionId = tc_id($in['session_id'] ?? null);
$raw = tc_text($in['barcode'] ?? '', 500);
$source = $in['source'] ?? 'scan';
$source = in_array($source, ['scan', 'typed', 'import'], true) ? $source : 'scan';
$qtyIn = isset($in['qty']) ? (int)$in['qty'] : 1;
$qtyIn = max(1, min(99, $qtyIn));

if ($sessionId === null) {
    tc_fail('session_id is required.', 400);
}
if ($raw === '') {
    tc_fail('barcode is required.', 400);
}

try {
    $ctx = tc_require_auth();
    $repo = tc_repo($ctx);
    if (!$repo->openSession($sessionId)) {
        tc_fail('That batch is closed. Reload to start a new one.', 404);
    }
    if ($repo->countItems($sessionId) >= TC_SESSION_ITEM_LIMIT) {
        tc_fail('This batch is full (' . TC_SESSION_ITEM_LIMIT . ' items). Commit it and start another.', 409);
    }

    // Validate
    $c = Capture::classify($raw);
    if ($c === null) {
        $id = $repo->insertItem($sessionId, $raw, 'barcode', $raw, $source, 'not_found', $qtyIn,
            'Couldn\'t read that as a box barcode or a set number.');
        tc_respond(['ok' => true] + tc_item_out($repo->item($id), $repo));
    }

    // De-duplicate within the batch
    $existing = $repo->activeItemByKey($sessionId, $c['key']);
    if ($existing) {
        $repo->insertItem($sessionId, $raw, $c['kind'], $c['key'], $source, 'duplicate', 1);
        tc_respond(array_merge(tc_item_out($existing, $repo),
            ['ok' => true, 'status' => 'duplicate', 'duplicate_of' => (int)$existing['id']]));
    }

    // Stage as pending, then enrich
    $id = $repo->insertItem($sessionId, $raw, $c['kind'], $c['key'], $source, 'pending', $qtyIn);
    try {
        $r = tc_resolver($repo)->resolve($c['kind'], $c['key']);
    } catch (UpstreamException $e) {
        $repo->resolveItem($id, ['status' => 'error', 'message' => $e->getMessage()]);
        error_log('[ThingCollector] lookup failed: ' . $e->getMessage());
        tc_respond(['ok' => false, 'error' => $e->getMessage()] + tc_item_out($repo->item($id), $repo), 502);
    }

    // The same set reached by a different code (typed number, then the box barcode)
    if ($r['status'] === 'found') {
        $other = $repo->foundItemBySetNum($sessionId, $r['set_num'], $id);
        if ($other) {
            $repo->resolveItem($id, ['status' => 'duplicate'] + $r);
            tc_respond(array_merge(tc_item_out($other, $repo),
                ['ok' => true, 'status' => 'duplicate', 'duplicate_of' => (int)$other['id']]));
        }
    }

    $repo->resolveItem($id, $r);
    if ($r['status'] === 'found') {
        // Already owned: default to adding no extra copies, so re-scanning is safe.
        if ($repo->ownedSet($r['set_num'])) {
            $repo->setItemQty($id, 0);
        }
    }
    $repo->deleteErrorRows($sessionId, $c['key'], $id);

    tc_respond(['ok' => true] + tc_item_out($repo->item($id), $repo));
} catch (Throwable $e) {
    tc_fail('Something went wrong saving that scan.', 500, $e);
}
