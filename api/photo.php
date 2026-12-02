<?php
/**
 * One kept photo (src/Photos.php), to someone who can see its card: people in its
 * collection, or people the card's place is shared with. ?id=12, plus &size=thumb for
 * the small copy. Never cached by anything shared, and never sniffed as anything but a JPEG.
 */
require __DIR__ . '/bootstrap.php';

function tc_photo_missing(int $status): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $status === 404 ? 'Not found.' : 'Sign in to see this photo.';
    exit;
}

try {
    $ctx = tc_load_auth();
    if ($ctx === null) {
        tc_photo_missing(401);
    }
    $id = tc_id($_GET['id'] ?? null);
    $db = Database::connection();
    $photo = $id !== null ? Photos::get($db, $id) : null;
    // Someone who can't see it is told it doesn't exist, the same as a wrong number.
    if ($photo === null || !Photos::canView($db, (int)$ctx['user_id'], $photo)) {
        tc_photo_missing(404);
    }
    $path = Photos::path((string)$photo['file'], ($_GET['size'] ?? '') === 'thumb');
    if (!is_file($path)) {
        tc_photo_missing(404);
    }
    $etag = '"' . $photo['file'] . (($_GET['size'] ?? '') === 'thumb' ? 't' : '') . '"';
    header('Content-Type: image/jpeg');
    header('X-Content-Type-Options: nosniff');
    header('Content-Security-Policy: default-src \'none\'');
    // A photo never changes (a new one gets a new file), so the browser may keep it, privately.
    header('Cache-Control: private, max-age=604800, immutable');
    header('ETag: ' . $etag);
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    header('Content-Length: ' . filesize($path));
    readfile($path);
} catch (Throwable $e) {
    error_log('[ThingCollector] photo: ' . $e->getMessage());
    tc_photo_missing(404);
}
