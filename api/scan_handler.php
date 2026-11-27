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
    if ($repo->countStaged($sessionId) >= TC_SESSION_ITEM_LIMIT) {
        tc_fail('This batch is full (' . TC_SESSION_ITEM_LIMIT . ' items). Commit it and start another.', 409);
    }

    // Validate
    $lookup = tc_source($repo);
    $c = $lookup->classify($raw);
    if ($c === null) {
        $id = $repo->insertStaged($sessionId, $raw, 'barcode', $raw, $source, 'not_found', $qtyIn,
            Kinds::get($repo->kind())['words']['unreadable']);
        tc_respond(['ok' => true] + tc_staged_out($repo->staged($id), $repo));
    }

    // A 978/979 barcode is always a book. A collection that looks things up some other
    // way (LEGO) can't use it, so say where it belongs instead of a confusing miss.
    // Hand-filled collections keep it like any barcode.
    $def = Kinds::get($repo->kind());
    if ($c['type'] === 'barcode' && Isbn::isBookland($c['key']) && $def['source'] !== null && $def['source'] !== 'books') {
        $id = $repo->insertStaged($sessionId, $raw, 'barcode', $c['key'], $source, 'not_found', $qtyIn);
        $repo->resolveStaged($id, ['status' => 'not_found', 'match_source' => 'bookland',
            'message' => 'That\'s a book (ISBN ' . Isbn::display($c['key']) . '). Books go in a books collection.']);
        tc_respond(['ok' => true] + tc_staged_out($repo->staged($id), $repo));
    }

    // De-duplicate within the batch
    $existing = $repo->activeStagedByKey($sessionId, $c['key']);
    if ($existing) {
        $repo->insertStaged($sessionId, $raw, $c['type'], $c['key'], $source, 'duplicate', 1);
        tc_respond(array_merge(tc_staged_out($existing, $repo),
            ['ok' => true, 'status' => 'duplicate', 'duplicate_of' => (int)$existing['id']]));
    }

    // Stage as pending, then enrich
    $id = $repo->insertStaged($sessionId, $raw, $c['type'], $c['key'], $source, 'pending', $qtyIn);
    try {
        $r = $lookup->resolve($c['type'], $c['key']);
    } catch (UpstreamException $e) {
        $repo->resolveStaged($id, ['status' => 'error', 'message' => $e->getMessage()]);
        error_log('[ThingCollector] lookup failed: ' . $e->getMessage());
        tc_respond(['ok' => false, 'error' => $e->getMessage()] + tc_staged_out($repo->staged($id), $repo), 502);
    }

    // The same thing reached by a different code (typed number, then the box barcode)
    if ($r['status'] === 'found') {
        $other = $repo->foundStagedByIdentifier($sessionId, $r['identifier'], $id);
        if ($other) {
            $repo->resolveStaged($id, ['status' => 'duplicate'] + $r);
            tc_respond(array_merge(tc_staged_out($other, $repo),
                ['ok' => true, 'status' => 'duplicate', 'duplicate_of' => (int)$other['id']]));
        }
    }

    $repo->resolveStaged($id, $r);
    if ($r['status'] === 'found') {
        // Already owned: default to adding no extra copies, so re-scanning is safe.
        if ($repo->ownedItem($r['identifier'])) {
            $repo->setStagedQty($id, 0);
        }
    }
    $repo->deleteErrorRows($sessionId, $c['key'], $id);

    tc_respond(['ok' => true] + tc_staged_out($repo->staged($id), $repo));
} catch (Throwable $e) {
    tc_fail('Something went wrong saving that scan.', 500, $e);
}
