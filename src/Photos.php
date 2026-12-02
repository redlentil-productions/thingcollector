<?php

/**
 * Photos kept on cards. When someone reads or identifies a thing from photos and leaves
 * "Keep photos on the card" on, the photos that passed LabelReader's content check are
 * stored with the card. A photo that was blocked is never written anywhere.
 *
 * Files live in a `photos` folder beside the database (TC_DB_PATH), so outside the web
 * root on a normal install; api/photo.php serves them to people who can see the card.
 * Every photo is re-encoded with GD before it's saved: that strips anything hidden in the
 * file (location, camera details) and caps its size. Each has a full copy (LONG_EDGE)
 * and a small one for lists and the card's cover (THUMB_EDGE).
 *
 * A photo belongs to a batch row until the batch is added, then to the card. Rows go when
 * their card, collection or batch does (the database cascades or sweep() drops them), and
 * sweep() deletes any file no row points at.
 */
final class Photos
{
    const LONG_EDGE = 1568;
    const THUMB_EDGE = 480;
    /** Files newer than this are left by sweep(): they may belong to a photo being saved now. */
    const SWEEP_GRACE = 600;

    /** The site can keep photos: GD can re-encode JPEGs. */
    public static function available(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagejpeg');
    }

    public static function dir(): string
    {
        return dirname(TC_DB_PATH) . '/photos';
    }

    /** Most bytes of photos one person may keep (TC_PHOTO_STORAGE_MB, 200 unless set; 0 = no cap). */
    public static function quotaBytes(): int
    {
        $mb = defined('TC_PHOTO_STORAGE_MB') ? (int)TC_PHOTO_STORAGE_MB : 200;
        return max(0, $mb) * 1024 * 1024;
    }

    public static function usedBytes(PDO $db, int $userId): int
    {
        $st = $db->prepare('SELECT COALESCE(SUM(bytes), 0) FROM photos WHERE user_id = :u');
        $st->execute([':u' => $userId]);
        return (int)$st->fetchColumn();
    }

    /** "api/photo.php?id=12&size=thumb": relative, like every URL in the app. */
    public static function url(int $id, bool $thumb = true): string
    {
        return 'api/photo.php?id=' . $id . ($thumb ? '&size=thumb' : '');
    }

    /**
     * Keep photos that passed the content check, for a batch row.
     * @param string[] $photos the bytes as sent
     * @return array{ids:int[],note:?string} what was kept, and why not, if something wasn't
     */
    public static function keep(PDO $db, int $collectionId, int $userId, int $stagedId, array $photos): array
    {
        if (!self::available()) {
            return ['ids' => [], 'note' => 'This site can\'t keep photos (PHP\'s GD extension is off).'];
        }
        if (!self::ensureDir()) {
            error_log('[ThingCollector] can\'t write the photos folder ' . self::dir());
            return ['ids' => [], 'note' => 'The photos couldn\'t be kept this time.'];
        }
        $quota = self::quotaBytes();
        $used = self::usedBytes($db, $userId);
        $ids = [];
        $note = null;
        $st = $db->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM photos WHERE capture_item_id = :s');
        $st->execute([':s' => $stagedId]);
        $pos = (int)$st->fetchColumn();
        $ins = $db->prepare('INSERT INTO photos (collection_id, capture_item_id, user_id, file, bytes, width, height, position)
            VALUES (:c, :s, :u, :f, :b, :w, :h, :p)');
        foreach ($photos as $bytes) {
            $img = self::encode((string)$bytes);
            if ($img === null) {
                continue;
            }
            $size = strlen($img['full']) + strlen($img['thumb']);
            if ($quota > 0 && $used + $size > $quota) {
                $note = 'You\'ve used your ' . (int)round($quota / 1048576) . ' MB of kept photos, so these weren\'t kept. Remove some from cards to make room.';
                break;
            }
            $file = bin2hex(random_bytes(16));
            if (@file_put_contents(self::path($file, false), $img['full'], LOCK_EX) === false
                || @file_put_contents(self::path($file, true), $img['thumb'], LOCK_EX) === false) {
                @unlink(self::path($file, false));
                $note = 'The photos couldn\'t be kept this time.';
                break;
            }
            $ins->execute([':c' => $collectionId, ':s' => $stagedId, ':u' => $userId, ':f' => $file, ':b' => $size,
                ':w' => $img['width'], ':h' => $img['height'], ':p' => $pos++]);
            $ids[] = (int)$db->lastInsertId();
            $used += $size;
        }
        return ['ids' => $ids, 'note' => $note];
    }

    /**
     * A clean JPEG of the photo and a small copy, or null if GD can't open it.
     * @return array{full:string,thumb:string,width:int,height:int}|null
     */
    public static function encode(string $bytes)
    {
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }
        $full = self::scaled($src, self::LONG_EDGE, 85);
        $thumb = self::scaled($src, self::THUMB_EDGE, 80);
        $w = imagesx($src);
        $h = imagesy($src);
        $s = min(1, self::LONG_EDGE / max($w, $h));
        imagedestroy($src);
        return ['full' => $full, 'thumb' => $thumb, 'width' => (int)round($w * $s), 'height' => (int)round($h * $s)];
    }

    private static function scaled($src, int $edge, int $quality): string
    {
        $w = imagesx($src);
        $h = imagesy($src);
        $s = min(1, $edge / max($w, $h));
        $dst = imagecreatetruecolor(max(1, (int)round($w * $s)), max(1, (int)round($h * $s)));
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // a transparent PNG gets white, not black
        imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
        ob_start();
        imagejpeg($dst, null, $quality);
        imagedestroy($dst);
        return (string)ob_get_clean();
    }

    /** A card's photos, in order: [['id' => 12, 'url' => ..., 'full_url' => ...], ...]. */
    public static function forItem(PDO $db, int $itemId): array
    {
        $st = $db->prepare('SELECT id FROM photos WHERE item_id = :i ORDER BY position, id');
        $st->execute([':i' => $itemId]);
        return array_map(function ($id) {
            $id = (int)$id;
            return ['id' => $id, 'url' => self::url($id), 'full_url' => self::url($id, false)];
        }, $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** One photo's row, or null. */
    public static function get(PDO $db, int $id)
    {
        $st = $db->prepare('SELECT p.*, i.location_id FROM photos p LEFT JOIN items i ON i.id = p.item_id WHERE p.id = :id');
        $st->execute([':id' => $id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Whoever can see the card sees its photos: people in its collection, and people its
     * place is shared with. A batch row's photos only to people in the collection.
     */
    public static function canView(PDO $db, int $userId, array $photo): bool
    {
        $st = $db->prepare('SELECT 1 FROM collection_members WHERE collection_id = :c AND user_id = :u');
        $st->execute([':c' => (int)$photo['collection_id'], ':u' => $userId]);
        if ($st->fetchColumn()) {
            return true;
        }
        return $photo['item_id'] !== null && $photo['location_id'] !== null
            && (new Locations($db, $userId))->canSee((int)$photo['location_id']);
    }

    public static function path(string $file, bool $thumb): string
    {
        return self::dir() . '/' . $file . ($thumb ? '.t' : '') . '.jpg';
    }

    /**
     * Remove one of a collection's photos. If it was the card's cover, the next photo
     * (or none) becomes the cover.
     */
    public static function delete(PDO $db, int $id, int $collectionId): bool
    {
        $st = $db->prepare('SELECT item_id, file FROM photos WHERE id = :id AND collection_id = :c');
        $st->execute([':id' => $id, ':c' => $collectionId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $db->prepare('DELETE FROM photos WHERE id = :id')->execute([':id' => $id]);
        @unlink(self::path((string)$row['file'], false));
        @unlink(self::path((string)$row['file'], true));
        if ($row['item_id'] !== null) {
            $next = self::forItem($db, (int)$row['item_id']);
            $db->prepare('UPDATE items SET image_url = :n WHERE id = :i AND image_url = :old')->execute([
                ':n' => $next ? $next[0]['url'] : null, ':i' => (int)$row['item_id'], ':old' => self::url($id),
            ]);
        }
        return true;
    }

    /**
     * Tidy up after anything is removed: drop rows for photos whose card is gone, or whose
     * batch was discarded or added without them; then delete files no row points at.
     * @return int files deleted
     */
    public static function sweep(PDO $db, ?int $now = null): int
    {
        $db->exec("DELETE FROM photos WHERE item_id IS NULL AND (capture_item_id IS NULL OR capture_item_id NOT IN
            (SELECT ci.id FROM capture_items ci JOIN capture_sessions cs ON cs.id = ci.session_id WHERE cs.status = 'open'))");
        $dir = self::dir();
        if (!is_dir($dir)) {
            return 0;
        }
        $known = array_flip($db->query('SELECT file FROM photos')->fetchAll(PDO::FETCH_COLUMN));
        $cutoff = ($now ?? time()) - self::SWEEP_GRACE;
        $gone = 0;
        foreach (glob($dir . '/*.jpg') ?: [] as $path) {
            $file = preg_replace('/(\.t)?\.jpg$/', '', basename($path));
            if (!isset($known[$file]) && (int)@filemtime($path) < $cutoff && @unlink($path)) {
                $gone++;
            }
        }
        return $gone;
    }

    /** The folder, with a rule that keeps the web server from serving it directly. */
    private static function ensureDir(): bool
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return false;
        }
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "# Served only through api/photo.php\n"
                . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
        }
        return is_writable($dir);
    }
}
