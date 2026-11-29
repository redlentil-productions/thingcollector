<?php

/** Users, collections, memberships and signed-in sessions. Every account SQL statement lives here. */
final class Accounts
{
    const COOKIE = 'tc_auth';
    /** The cookie's name before the rename; still read so nobody is signed out by an upgrade. */
    const LEGACY_COOKIE = 'brickscan_auth';
    const MAX_MEMBERS = 25;

    /** @var PDO */
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    private function now(): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z');
    }

    // ------------------------------------------------------------ who may sign in

    public static function isAllowlisted(string $email): bool
    {
        if (TC_ALLOW_ANY_GOOGLE_ACCOUNT) {
            return true;
        }
        foreach (TC_ALLOWED_EMAILS as $a) {
            if (strcasecmp(trim($a), $email) === 0) {
                return true;
            }
        }
        return false;
    }

    /** The first allowlisted address inherits the inventory from before accounts existed. */
    public static function isAdmin(string $email): bool
    {
        $first = TC_ALLOWED_EMAILS[0] ?? '';
        return $first !== '' && strcasecmp(trim($first), $email) === 0;
    }

    /** Whether a collection or a location has been shared with this address. */
    public function hasInvite(string $email): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM collection_members WHERE email = :e1 UNION SELECT 1 FROM location_members WHERE email = :e2 LIMIT 1');
        $st->execute([':e1' => $email, ':e2' => $email]);
        return (bool)$st->fetchColumn();
    }

    /** Whether any location is shared with this person (they may have no collection at all). */
    public function hasSharedLocation(int $userId): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM location_members WHERE user_id = :u LIMIT 1');
        $st->execute([':u' => $userId]);
        return (bool)$st->fetchColumn();
    }

    // ------------------------------------------------------------ users

    public function upsertUser(array $claims): array
    {
        $st = $this->db->prepare('SELECT * FROM users WHERE google_sub = :s');
        $st->execute([':s' => (string)$claims['sub']]);
        $u = $st->fetch();
        $p = [
            ':s' => (string)$claims['sub'],
            ':e' => (string)$claims['email'],
            ':n' => isset($claims['name']) ? (function_exists('mb_substr') ? mb_substr((string)$claims['name'], 0, 120, 'UTF-8') : substr((string)$claims['name'], 0, 120)) : null,
            ':p' => isset($claims['picture']) && preg_match('~^https://~', (string)$claims['picture']) ? (string)$claims['picture'] : null,
            ':now' => $this->now(),
        ];
        if ($u) {
            $this->db->prepare('UPDATE users SET email = :e, name = :n, picture = :p, last_login_at = :now WHERE google_sub = :s')->execute($p);
        } else {
            $this->db->prepare('INSERT INTO users (google_sub, email, name, picture, last_login_at) VALUES (:s, :e, :n, :p, :now)')->execute($p);
        }
        $st->execute([':s' => (string)$claims['sub']]);
        return $st->fetch();
    }

    /** Invitations are by email; attach them to the account the first time it signs in. */
    public function claimInvites(int $userId, string $email): void
    {
        foreach (['collection_members', 'location_members'] as $t) {
            $st = $this->db->prepare("UPDATE $t SET user_id = :u WHERE email = :e AND user_id IS NULL");
            $st->execute([':u' => $userId, ':e' => $email]);
        }
    }

    /**
     * The admin (first allowlisted address) claims the inventory from before accounts
     * existed, if nobody owns it yet. Everyone else starts with no collection and picks
     * a kind for their first one on the collections screen.
     */
    public function claimLegacyInventory(array $user): void
    {
        if (!self::isAdmin($user['email'])) {
            return;
        }
        $st = $this->db->prepare("SELECT 1 FROM collection_members WHERE user_id = :u AND role = 'owner' LIMIT 1");
        $st->execute([':u' => (int)$user['id']]);
        if ($st->fetchColumn()) {
            return;
        }
        $cid = $this->db->query(
            "SELECT c.id FROM collections c WHERE NOT EXISTS
               (SELECT 1 FROM collection_members m WHERE m.collection_id = c.id AND m.role = 'owner')
             ORDER BY c.id LIMIT 1"
        )->fetchColumn();
        if ($cid === false) {
            return;
        }
        $cid = (int)$cid;
        $this->db->prepare(
            "INSERT INTO collection_members (collection_id, email, user_id, role) VALUES (:c, :e, :u, 'owner')
             ON CONFLICT(collection_id, email) DO UPDATE SET user_id = excluded.user_id, role = 'owner'"
        )->execute([':c' => $cid, ':e' => $user['email'], ':u' => (int)$user['id']]);
        $this->adoptLocations($cid, (int)$user['id']);
    }

    /**
     * A collection that had no owner (the pre-accounts inventory) has its own locations.
     * Once it is claimed they join its new owner's list; a name they already have is
     * merged into theirs.
     */
    private function adoptLocations(int $cid, int $userId): void
    {
        $st = $this->db->prepare('SELECT id, name FROM locations WHERE collection_id = :c');
        $st->execute([':c' => $cid]);
        foreach ($st->fetchAll() as $l) {
            $same = $this->db->prepare('SELECT id FROM locations WHERE owner_user_id = :u AND name = :n COLLATE NOCASE');
            $same->execute([':u' => $userId, ':n' => $l['name']]);
            $keep = $same->fetchColumn();
            if ($keep === false) {
                $this->db->prepare('UPDATE locations SET owner_user_id = :u, collection_id = NULL WHERE id = :id')
                    ->execute([':u' => $userId, ':id' => $l['id']]);
                continue;
            }
            foreach (['items', 'capture_sessions'] as $t) {
                $this->db->prepare("UPDATE $t SET location_id = :k WHERE location_id = :id")->execute([':k' => $keep, ':id' => $l['id']]);
            }
            $this->db->prepare('DELETE FROM locations WHERE id = :id')->execute([':id' => $l['id']]);
        }
    }

    // ------------------------------------------------------------ collections

    /**
     * Delete a collection and everything in it: cards, locations, batches and sharing
     * (the database cascades). Lookup caches are shared facts and stay.
     */
    public function deleteCollection(int $collectionId): void
    {
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->prepare('DELETE FROM collections WHERE id = :c')->execute([':c' => $collectionId]);
    }

    public function collectionKind(int $collectionId): string
    {
        $st = $this->db->prepare('SELECT kind FROM collections WHERE id = :c');
        $st->execute([':c' => $collectionId]);
        return (string)($st->fetchColumn() ?: 'lego');
    }

    /** Whether this person already owns a collection of this kind. */
    public function ownsKind(int $userId, string $kind): bool
    {
        $st = $this->db->prepare(
            "SELECT 1 FROM collection_members m JOIN collections c ON c.id = m.collection_id
              WHERE m.user_id = :u AND m.role = 'owner' AND c.kind = :k LIMIT 1"
        );
        $st->execute([':u' => $userId, ':k' => $kind]);
        return $st->fetchColumn() !== false;
    }

    /** A new drawer of the given kind, owned by this person. Returns its id. */
    public function createCollection(int $userId, string $email, string $name, string $kind): int
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO collections (name, kind) VALUES (:n, :k)')->execute([':n' => $name, ':k' => $kind]);
            $cid = (int)$this->db->lastInsertId();
            $this->db->prepare(
                "INSERT INTO collection_members (collection_id, email, user_id, role) VALUES (:c, :e, :u, 'owner')"
            )->execute([':c' => $cid, ':e' => $email, ':u' => $userId]);
            $this->db->commit();
            return $cid;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function user(int $userId): array
    {
        $st = $this->db->prepare('SELECT * FROM users WHERE id = :u');
        $st->execute([':u' => $userId]);
        return $st->fetch() ?: [];
    }

    /** The locations this person owns (every collection they own uses them). */
    public function ownLocations(int $userId): array
    {
        $st = $this->db->prepare(
            "SELECT l.id, l.parent_id, l.name, l.note, l.created_at,
                    (SELECT GROUP_CONCAT(m.email, ', ') FROM location_members m WHERE m.location_id = l.id) AS shared_with
               FROM locations l WHERE l.owner_user_id = :u ORDER BY l.name COLLATE NOCASE"
        );
        $st->execute([':u' => $userId]);
        $rows = $st->fetchAll();
        // "House › Living room": where each place sits.
        $byId = array_column($rows, null, 'id');
        foreach ($rows as &$r) {
            $path = [];
            for ($p = $r['parent_id']; $p !== null && isset($byId[$p]); $p = $byId[$p]['parent_id']) {
                array_unshift($path, $byId[$p]['name']);
            }
            $r['inside'] = implode(' › ', $path);
        }
        unset($r);
        return $rows;
    }

    /**
     * Delete an account and everything it owns: collections it owns (with their
     * inventories, batches and sharing, even when shared), its places in other people's
     * collections and invitations to its address, its locations and sign-ins.
     * Lookup caches and learned barcodes are shared facts about products and stay.
     */
    public function deleteAccount(int $userId, string $email): void
    {
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->beginTransaction();
        try {
            $this->db->prepare("DELETE FROM collections WHERE id IN
                (SELECT collection_id FROM collection_members WHERE user_id = :u AND role = 'owner')")->execute([':u' => $userId]);
            $this->db->prepare('DELETE FROM collection_members WHERE user_id = :u OR email = :e')->execute([':u' => $userId, ':e' => $email]);
            $this->db->prepare('DELETE FROM location_members WHERE user_id = :u OR email = :e')->execute([':u' => $userId, ':e' => $email]);
            $this->db->prepare('DELETE FROM users WHERE id = :u')->execute([':u' => $userId]); // sessions and locations cascade
            LookupLimits::forget($this->db, $userId);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * The collections this person can open. `name` is what to call each one (see
     * Kinds::collectionName); `owner` names whoever shared it, for ones that aren't theirs.
     */
    public function memberships(int $userId): array
    {
        $st = $this->db->prepare(
            "SELECT c.id, c.name, c.kind, m.role,
                    (SELECT COUNT(*) FROM items s WHERE s.collection_id = c.id) AS item_count,
                    (SELECT COUNT(*) FROM collection_members o WHERE o.collection_id = c.id AND o.id <> m.id) AS others,
                    (SELECT COALESCE(NULLIF(u.name, ''), o.email) FROM collection_members o LEFT JOIN users u ON u.id = o.user_id
                      WHERE o.collection_id = c.id AND o.role = 'owner' ORDER BY o.id LIMIT 1) AS owner
               FROM collection_members m JOIN collections c ON c.id = m.collection_id
              WHERE m.user_id = :u"
        );
        $st->execute([':u' => $userId]);
        $out = array_map(function ($r) {
            return ['id' => (int)$r['id'], 'name' => Kinds::collectionName((string)$r['kind'], (string)$r['name']),
                'kind' => $r['kind'], 'named' => Kinds::get((string)$r['kind'])['named'], 'role' => $r['role'],
                'owner' => $r['role'] === 'owner' ? null : $r['owner'],
                'item_count' => (int)$r['item_count'], 'others' => (int)$r['others']];
        }, $st->fetchAll());
        // Their own first, then by name, then oldest first among same-named ones.
        usort($out, function ($a, $b) {
            return [$a['role'] !== 'owner', strtolower($a['name']), $a['id']] <=> [$b['role'] !== 'owner', strtolower($b['name']), $b['id']];
        });
        return $out;
    }

    public function role(int $userId, int $collectionId)
    {
        $st = $this->db->prepare('SELECT role FROM collection_members WHERE user_id = :u AND collection_id = :c');
        $st->execute([':u' => $userId, ':c' => $collectionId]);
        $r = $st->fetchColumn();
        return $r === false ? null : $r;
    }

    public function renameCollection(int $id, string $name): void
    {
        $this->db->prepare('UPDATE collections SET name = :n WHERE id = :id')->execute([':n' => $name, ':id' => $id]);
    }

    public function members(int $collectionId): array
    {
        $st = $this->db->prepare(
            "SELECT m.id, m.email, m.role, m.user_id, u.name, u.picture, m.added_at
               FROM collection_members m LEFT JOIN users u ON u.id = m.user_id
              WHERE m.collection_id = :c
              ORDER BY (m.role = 'owner') DESC, m.email COLLATE NOCASE"
        );
        $st->execute([':c' => $collectionId]);
        return array_map(function ($r) {
            return ['id' => (int)$r['id'], 'email' => $r['email'], 'role' => $r['role'], 'name' => $r['name'],
                'picture' => $r['picture'], 'pending' => $r['user_id'] === null, 'user_id' => $r['user_id'] !== null ? (int)$r['user_id'] : null];
        }, $st->fetchAll());
    }

    /** @return int|null new member id, or null if that email is already a member */
    public function addMember(int $collectionId, string $email)
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM collection_members WHERE collection_id = :c');
        $st->execute([':c' => $collectionId]);
        if ((int)$st->fetchColumn() >= self::MAX_MEMBERS) {
            throw new RangeException('A collection can be shared with at most ' . self::MAX_MEMBERS . ' people.');
        }
        $u = $this->db->prepare('SELECT id FROM users WHERE email = :e ORDER BY id LIMIT 1');
        $u->execute([':e' => $email]);
        $uid = $u->fetchColumn();
        $ins = $this->db->prepare(
            "INSERT INTO collection_members (collection_id, email, user_id, role) VALUES (:c, :e, :u, 'member')
             ON CONFLICT(collection_id, email) DO NOTHING"
        );
        $ins->execute([':c' => $collectionId, ':e' => $email, ':u' => $uid === false ? null : (int)$uid]);
        return $ins->rowCount() > 0 ? (int)$this->db->lastInsertId() : null;
    }

    public function member(int $collectionId, int $memberId)
    {
        $st = $this->db->prepare('SELECT * FROM collection_members WHERE id = :id AND collection_id = :c');
        $st->execute([':id' => $memberId, ':c' => $collectionId]);
        return $st->fetch() ?: null;
    }

    public function removeMember(int $memberId): void
    {
        $this->db->prepare('DELETE FROM collection_members WHERE id = :id')->execute([':id' => $memberId]);
    }

    // ------------------------------------------------------------ signed-in sessions

    /** @return array{token:string,csrf:string} */
    public function createSession(int $userId, ?int $collectionId): array
    {
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(24));
        $this->db->prepare(
            'INSERT INTO auth_sessions (token_hash, user_id, collection_id, csrf_token, user_agent, expires_at)
             VALUES (:h, :u, :c, :csrf, :ua, :exp)'
        )->execute([
            ':h' => hash('sha256', $token), ':u' => $userId, ':c' => $collectionId, ':csrf' => $csrf,
            ':ua' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200),
            ':exp' => gmdate('Y-m-d\TH:i:s.000\Z', time() + TC_SESSION_DAYS * 86400),
        ]);
        if (random_int(1, 50) === 1) { // tidy up now and then
            $this->db->prepare('DELETE FROM auth_sessions WHERE expires_at < :now')->execute([':now' => $this->now()]);
        }
        return ['token' => $token, 'csrf' => $csrf];
    }

    /** The signed-in session for a cookie value, extended while in use; or null. */
    public function findSession(string $token)
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        $st = $this->db->prepare(
            'SELECT a.token_hash, a.user_id, a.collection_id, a.csrf_token, a.expires_at, a.last_seen_at,
                    u.email, u.name, u.picture
               FROM auth_sessions a JOIN users u ON u.id = a.user_id
              WHERE a.token_hash = :h'
        );
        $st->execute([':h' => $hash]);
        $row = $st->fetch();
        if (!$row) {
            return null;
        }
        if (strtotime($row['expires_at']) < time()) {
            $this->deleteSession($hash);
            return null;
        }
        // Sliding expiry, written at most hourly so ordinary requests stay read-only.
        if (strtotime($row['last_seen_at']) < time() - 3600) {
            $this->db->prepare('UPDATE auth_sessions SET last_seen_at = :now, expires_at = :exp WHERE token_hash = :h')
                ->execute([':now' => $this->now(), ':exp' => gmdate('Y-m-d\TH:i:s.000\Z', time() + TC_SESSION_DAYS * 86400), ':h' => $hash]);
        }
        return $row;
    }

    public function setSessionCollection(string $hash, int $collectionId): void
    {
        $this->db->prepare('UPDATE auth_sessions SET collection_id = :c WHERE token_hash = :h')
            ->execute([':c' => $collectionId, ':h' => $hash]);
    }

    public function deleteSession(string $hash): void
    {
        $this->db->prepare('DELETE FROM auth_sessions WHERE token_hash = :h')->execute([':h' => $hash]);
    }

    // ------------------------------------------------------------ cookie

    /** The app's folder as a URL path, e.g. "/apps/bricks/", from index.php or api/*.php. */
    public static function basePath(): string
    {
        $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
        if (basename($dir) === 'api') {
            $dir = dirname($dir);
        }
        return rtrim($dir, '/') . '/';
    }

    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    /**
     * TC_COOKIE_DOMAIN (e.g. "thingcollector.app") when this request's host is that domain or
     * one of its subdomains, so one sign-in covers books., lego. and the rest; otherwise "".
     */
    public static function cookieDomain(): string
    {
        $domain = strtolower(ltrim((string)TC_COOKIE_DOMAIN, '.'));
        if ($domain === '') {
            return '';
        }
        $host = strtolower((string)parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
        if ($host === $domain || substr($host, -strlen($domain) - 1) === '.' . $domain) {
            return $domain;
        }
        return '';
    }

    /** $hostOnly leaves out Domain=, to reach a cookie that was set without one. */
    public static function setCookie(string $value, int $expires, string $name = self::COOKIE, bool $hostOnly = false): void
    {
        $domain = $hostOnly ? '' : self::cookieDomain();
        $opts = 'path=' . self::basePath() . ($domain !== '' ? '; Domain=' . $domain : '')
            . '; HttpOnly; SameSite=Lax' . (self::isHttps() ? '; Secure' : '');
        $exp = $expires > 0 ? '; Expires=' . gmdate('D, d M Y H:i:s \G\M\T', $expires) . '; Max-Age=' . max(0, $expires - time()) : '';
        header('Set-Cookie: ' . $name . '=' . rawurlencode($value) . $exp . '; ' . $opts, false);
    }

    /** Signs this browser out: the current cookie, a host-only copy of it, and the pre-rename one. */
    public static function clearCookies(): void
    {
        self::setCookie('', 1);
        if (self::cookieDomain() !== '') {
            self::setCookie('', 1, self::COOKIE, true);
        }
        self::setCookie('', 1, self::LEGACY_COOKIE, true);
    }
}
