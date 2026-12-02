<?php

/**
 * A per-person cap on requests to outside lookup services (Rebrickable, UPCitemdb,
 * Open Library, MusicBrainz), so one account can't use up a shared free tier.
 * Only real outgoing requests count: anything already in the lookup cache is free.
 *
 * Counts live in kv_cache under "lookups:<user>:m:<minute>" and "lookups:<user>:d:<day>"
 * (days in UTC). TC_LOOKUPS_PER_MINUTE / TC_LOOKUPS_PER_DAY set the caps; 0 = no cap.
 */
final class LookupLimits
{
    /** Make HttpClient check this person's allowance before every outgoing request. */
    public static function guard(PDO $db, int $userId): void
    {
        HttpClient::$beforeRequest = function () use ($db, $userId) {
            self::spend($db, $userId, time());
        };
    }

    /**
     * Count one request, or refuse it with a message the batch can show.
     * @throws UpstreamException
     */
    public static function spend(PDO $db, int $userId, int $now): void
    {
        $perMin = (int)TC_LOOKUPS_PER_MINUTE;
        $perDay = (int)TC_LOOKUPS_PER_DAY;
        if ($perMin <= 0 && $perDay <= 0) {
            return;
        }
        $mKey = 'lookups:' . $userId . ':m:' . gmdate('Y-m-d\TH:i', $now);
        $dKey = 'lookups:' . $userId . ':d:' . gmdate('Y-m-d', $now);
        $st = $db->prepare('SELECT key, CAST(value AS INTEGER) AS n FROM kv_cache WHERE key IN (:m, :d)');
        $st->execute([':m' => $mKey, ':d' => $dKey]);
        $used = [];
        foreach ($st->fetchAll() as $r) {
            $used[$r['key']] = (int)$r['n'];
        }
        if ($perDay > 0 && ($used[$dKey] ?? 0) >= $perDay) {
            $hours = max(1, (int)ceil((strtotime('tomorrow', $now) - $now) / 3600));
            throw new UpstreamException('You\'ve reached today\'s limit of ' . $perDay . ' lookups. Things already looked up still fill in; new ones can be looked up again in about '
                . $hours . ($hours === 1 ? ' hour.' : ' hours.'));
        }
        if ($perMin > 0 && ($used[$mKey] ?? 0) >= $perMin) {
            throw new UpstreamException('That\'s a lot of lookups in one minute. Wait a moment, then retry.');
        }
        $up = $db->prepare("INSERT INTO kv_cache (key, value, expires_at) VALUES (:k, '1', :e)
            ON CONFLICT(key) DO UPDATE SET value = CAST(value AS INTEGER) + 1");
        $up->execute([':k' => $mKey, ':e' => $now + 120]);
        $up->execute([':k' => $dKey, ':e' => $now + 2 * 86400]);
        if (random_int(1, 50) === 1) {
            $db->prepare("DELETE FROM kv_cache WHERE key LIKE 'lookups:%' AND expires_at < :now")->execute([':now' => $now]);
        }
    }

    /**
     * Count one photo read (a paid request), or refuse it. TC_PHOTO_READS_PER_DAY caps
     * them per person per UTC day; 0 = no cap.
     * @throws UpstreamException
     */
    public static function spendPhoto(PDO $db, int $userId, int $now): void
    {
        $cap = (int)TC_PHOTO_READS_PER_DAY;
        if ($cap <= 0) {
            return;
        }
        $key = 'photos:' . $userId . ':d:' . gmdate('Y-m-d', $now);
        $st = $db->prepare('SELECT CAST(value AS INTEGER) FROM kv_cache WHERE key = :k');
        $st->execute([':k' => $key]);
        if ((int)$st->fetchColumn() >= $cap) {
            throw new UpstreamException('You\'ve read ' . $cap . ' photos today, the daily limit. Add things by hand, or read more photos tomorrow.');
        }
        $db->prepare("INSERT INTO kv_cache (key, value, expires_at) VALUES (:k, '1', :e)
            ON CONFLICT(key) DO UPDATE SET value = CAST(value AS INTEGER) + 1")->execute([':k' => $key, ':e' => $now + 2 * 86400]);
    }

    /**
     * Refuse photo reading for someone who has sent TC_PHOTO_BLOCKS_PER_DAY blocked photos
     * today (UTC), whoever's key would pay. Checked before a photo is sent anywhere.
     * @throws UpstreamException
     */
    public static function checkBlocked(PDO $db, int $userId, int $now): void
    {
        $cap = defined('TC_PHOTO_BLOCKS_PER_DAY') ? (int)TC_PHOTO_BLOCKS_PER_DAY : 3;
        if ($cap > 0 && self::blockedToday($db, $userId, $now) >= $cap) {
            throw new UpstreamException('Photo reading is paused for today: several of your photos showed things Thing Collector doesn\'t catalog. Add things by hand, or try again tomorrow.');
        }
    }

    /** Count a blocked photo (LabelReader found it showed something the site doesn't allow). */
    public static function noteBlocked(PDO $db, int $userId, int $now): void
    {
        $db->prepare("INSERT INTO kv_cache (key, value, expires_at) VALUES (:k, '1', :e)
            ON CONFLICT(key) DO UPDATE SET value = CAST(value AS INTEGER) + 1")
            ->execute([':k' => 'photoblocks:' . $userId . ':d:' . gmdate('Y-m-d', $now), ':e' => $now + 2 * 86400]);
    }

    public static function blockedToday(PDO $db, int $userId, int $now): int
    {
        $st = $db->prepare('SELECT CAST(value AS INTEGER) FROM kv_cache WHERE key = :k');
        $st->execute([':k' => 'photoblocks:' . $userId . ':d:' . gmdate('Y-m-d', $now)]);
        return (int)$st->fetchColumn();
    }

    /** Lookups counted today (UTC) for this person. */
    public static function usedToday(PDO $db, int $userId, int $now): int
    {
        $st = $db->prepare('SELECT CAST(value AS INTEGER) FROM kv_cache WHERE key = :k');
        $st->execute([':k' => 'lookups:' . $userId . ':d:' . gmdate('Y-m-d', $now)]);
        return (int)$st->fetchColumn();
    }

    /** Forget someone's counts (their account is being deleted). */
    public static function forget(PDO $db, int $userId): void
    {
        $st = $db->prepare("DELETE FROM kv_cache WHERE key LIKE :p");
        foreach (['lookups', 'photos', 'photoblocks'] as $prefix) {
            $st->execute([':p' => $prefix . ':' . $userId . ':%']);
        }
    }
}
