<?php

/**
 * Every catalog SQL statement. One instance works on one collection: every
 * query on items and batches is limited to $this->cid, and locations to the
 * collection owner's (shared by all their collections), so one
 * person's request can never read or change another collection.
 *
 * Two kinds of row are called items here:
 * - staged items (capture_items): scans waiting in a batch; methods say "staged"
 * - items (items): the catalog itself
 */
final class InventoryRepository
{
    /** @var PDO */
    private $db;
    /** @var int */
    private $cid;
    /** @var string|null */
    private $kind = null;
    /** @var int|null|false false = not looked up yet */
    private $owner = false;

    public function __construct(PDO $db, int $collectionId)
    {
        $this->db = $db;
        $this->cid = $collectionId;
    }

    private function now(): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z');
    }

    /** The collection's kind, e.g. 'lego'. */
    public function kind(): string
    {
        if ($this->kind === null) {
            $st = $this->db->prepare('SELECT kind FROM collections WHERE id = :c');
            $st->execute([':c' => $this->cid]);
            $this->kind = (string)($st->fetchColumn() ?: 'lego');
        }
        return $this->kind;
    }

    /** The user who owns this collection, or null for the pre-accounts inventory nobody has claimed yet. */
    public function ownerId(): ?int
    {
        if ($this->owner === false) {
            $st = $this->db->prepare(
                "SELECT MIN(user_id) FROM collection_members WHERE collection_id = :c AND role = 'owner' AND user_id IS NOT NULL"
            );
            $st->execute([':c' => $this->cid]);
            $v = $st->fetchColumn();
            $this->owner = $v === null || $v === false ? null : (int)$v;
        }
        return $this->owner;
    }

    /**
     * Which locations this collection uses: its owner's, shared by all their collections.
     * @return array{0:string,1:array} SQL condition on alias l, and its parameters
     */
    private function locationScope(): array
    {
        $owner = $this->ownerId();
        return $owner !== null
            ? ['l.owner_user_id = :lscope', [':lscope' => $owner]]
            : ['l.collection_id = :lscope', [':lscope' => $this->cid]];
    }

    /** details JSON text -> array (never null). */
    public static function details($json): array
    {
        $d = is_string($json) ? json_decode($json, true) : null;
        return is_array($d) ? $d : [];
    }

    private static function detailsJson(array $d): string
    {
        return $d ? json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '{}';
    }

    // ------------------------------------------------------------ batches

    public function startSession(?string $label): int
    {
        $st = $this->db->prepare('INSERT INTO capture_sessions (collection_id, device_label) VALUES (:c, :l)');
        $st->execute([':c' => $this->cid, ':l' => $label]);
        return (int)$this->db->lastInsertId();
    }

    public function openSession(int $id)
    {
        $st = $this->db->prepare("SELECT * FROM capture_sessions WHERE id = :id AND collection_id = :c AND status = 'open'");
        $st->execute([':id' => $id, ':c' => $this->cid]);
        $row = $st->fetch();
        return $row ?: null;
    }

    public function discardSession(int $id): bool
    {
        $st = $this->db->prepare("UPDATE capture_sessions SET status = 'discarded' WHERE id = :id AND collection_id = :c AND status = 'open'");
        $st->execute([':id' => $id, ':c' => $this->cid]);
        return $st->rowCount() > 0;
    }

    public function countStaged(int $sessionId): int
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM capture_items WHERE session_id = :s');
        $st->execute([':s' => $sessionId]);
        return (int)$st->fetchColumn();
    }

    public function sessionStaged(int $sessionId): array
    {
        $st = $this->db->prepare(
            "SELECT i.* FROM capture_items i
               JOIN capture_sessions c ON c.id = i.session_id
              WHERE i.session_id = :s AND c.collection_id = :c AND i.status <> 'duplicate'
              ORDER BY i.id DESC"
        );
        $st->execute([':s' => $sessionId, ':c' => $this->cid]);
        return $st->fetchAll();
    }

    // ------------------------------------------------------------ staged items

    public function activeStagedByKey(int $sessionId, string $key)
    {
        $st = $this->db->prepare(
            "SELECT * FROM capture_items WHERE session_id = :s AND item_key = :k
                AND status IN ('pending','found','not_found') ORDER BY id LIMIT 1"
        );
        $st->execute([':s' => $sessionId, ':k' => $key]);
        return $st->fetch() ?: null;
    }

    public function foundStagedByIdentifier(int $sessionId, string $identifier, int $exceptId)
    {
        $st = $this->db->prepare(
            "SELECT * FROM capture_items WHERE session_id = :s AND identifier = :n
                AND status = 'found' AND id <> :x ORDER BY id LIMIT 1"
        );
        $st->execute([':s' => $sessionId, ':n' => $identifier, ':x' => $exceptId]);
        return $st->fetch() ?: null;
    }

    public function staged(int $id)
    {
        $st = $this->db->prepare(
            'SELECT i.* FROM capture_items i JOIN capture_sessions c ON c.id = i.session_id
              WHERE i.id = :id AND c.collection_id = :c'
        );
        $st->execute([':id' => $id, ':c' => $this->cid]);
        return $st->fetch() ?: null;
    }

    /** @param string $inputType 'barcode' or 'identifier' */
    public function insertStaged(int $sessionId, string $raw, string $inputType, string $key, string $source, string $status, int $qty, ?string $message = null): int
    {
        $st = $this->db->prepare(
            'INSERT INTO capture_items (session_id, raw_value, input_type, item_key, source, status, kind, qty, message)
             VALUES (:s, :r, :t, :key, :src, :st, :kind, :q, :m)'
        );
        $st->execute([':s' => $sessionId, ':r' => $raw, ':t' => $inputType, ':key' => $key,
            ':src' => $source, ':st' => $status, ':kind' => $this->kind(), ':q' => $qty, ':m' => $message]);
        return (int)$this->db->lastInsertId();
    }

    /** Write a lookup result (the shared record shape (see LookupSource)) onto a staged item. */
    public function resolveStaged(int $id, array $r): void
    {
        $st = $this->db->prepare(
            'UPDATE capture_items SET status = :st, identifier = :n, match_source = :ms, title = :title,
                    creator = :cr, year = :y, image_url = :img, details = :d,
                    upc_title = :ut, message = :msg, resolved_at = :now
              WHERE id = :id'
        );
        $st->execute([
            ':st' => $r['status'], ':n' => $r['identifier'] ?? null, ':ms' => $r['match_source'] ?? null,
            ':title' => $r['title'] ?? null, ':cr' => $r['creator'] ?? null, ':y' => $r['year'] ?? null,
            ':img' => $r['image_url'] ?? null, ':d' => self::detailsJson($r['details'] ?? []),
            ':ut' => $r['upc_title'] ?? null, ':msg' => $r['message'] ?? null, ':now' => $this->now(), ':id' => $id,
        ]);
    }

    /** After a success, drop earlier failed attempts at the same key so a retry leaves one row. */
    public function deleteErrorRows(int $sessionId, string $key, int $keepId): void
    {
        $st = $this->db->prepare(
            "DELETE FROM capture_items WHERE session_id = :s AND item_key = :k AND status = 'error' AND id <> :id"
        );
        $st->execute([':s' => $sessionId, ':k' => $key, ':id' => $keepId]);
    }

    public function setStagedQty(int $id, int $qty): void
    {
        $st = $this->db->prepare(
            'UPDATE capture_items SET qty = :q WHERE id = :id
                AND session_id IN (SELECT id FROM capture_sessions WHERE collection_id = :c)'
        );
        $st->execute([':q' => $qty, ':id' => $id, ':c' => $this->cid]);
    }

    public function deleteStaged(int $id): void
    {
        $st = $this->db->prepare(
            'DELETE FROM capture_items WHERE id = :id
                AND session_id IN (SELECT id FROM capture_sessions WHERE collection_id = :c)'
        );
        $st->execute([':id' => $id, ':c' => $this->cid]);
    }

    // ------------------------------------------------------------ commit

    /**
     * One transaction. New items are inserted with the staged quantity; items already
     * in the catalog get the staged quantity added (default 0 for those, so re-scans are
     * safe) and move to the chosen location (never off one).
     */
    public function commitSession(int $sessionId, ?int $locationId): array
    {
        $this->db->beginTransaction();
        try {
            $items = $this->db->prepare("SELECT * FROM capture_items WHERE session_id = :s ORDER BY id");
            $items->execute([':s' => $sessionId]);
            $rows = $items->fetchAll();

            $find = $this->db->prepare('SELECT id FROM items WHERE identifier = :n AND collection_id = :c');
            $ins = $this->db->prepare(
                'INSERT INTO items (collection_id, kind, identifier, title, creator, year, image_url, barcode, details,
                                    quantity, location_id, session_id)
                 VALUES (:c, :kind, :n, :title, :cr, :y, :img, :bc, :d, :q, :loc, :s)'
            );
            $upd = $this->db->prepare(
                'UPDATE items SET quantity = quantity + :q,
                        location_id = COALESCE(:loc, location_id),
                        barcode = COALESCE(barcode, :bc),
                        updated_at = :now
                  WHERE id = :id'
            );

            $added = 0; $updated = 0; $skipped = 0; $ids = [];
            $seen = []; // merge two staged rows that resolved to the same item
            foreach ($rows as $r) {
                $hasId = ($r['identifier'] ?? '') !== '';
                if ($r['status'] !== 'found' || (!$hasId && ($r['title'] ?? '') === '')) {
                    $skipped++;
                    continue;
                }
                $qty = (int)$r['qty'];
                // Only a real barcode is kept (an unreadable capture is staged as type barcode too).
                $barcode = $r['input_type'] === 'barcode' && ctype_digit((string)$r['item_key']) && Capture::checksumOk((string)$r['item_key']) ? $r['item_key'] : null;
                // A hand-filled card has no identifier, so it is always a new card.
                $existing = false;
                if ($hasId) {
                    $find->execute([':n' => $r['identifier'], ':c' => $this->cid]);
                    $existing = $find->fetchColumn();
                }
                if ($existing === false) {
                    if ($qty < 1) { $skipped++; continue; }
                    $ins->execute([
                        ':c' => $this->cid, ':kind' => $r['kind'], ':n' => $r['identifier'],
                        ':title' => $r['title'] ?: $r['identifier'], ':cr' => $r['creator'], ':y' => $r['year'],
                        ':img' => $r['image_url'], ':bc' => $barcode, ':d' => $r['details'] ?: '{}', ':q' => $qty,
                        ':loc' => $locationId, ':s' => $sessionId,
                    ]);
                    $id = (int)$this->db->lastInsertId();
                    $added++;
                } else {
                    $id = (int)$existing;
                    if ($qty < 1 && $locationId === null) {
                        if (!isset($seen[$id])) { $skipped++; }
                        continue;
                    }
                    $upd->execute([':q' => $qty, ':loc' => $locationId, ':bc' => $barcode, ':now' => $this->now(), ':id' => $id]);
                    if (!isset($seen[$id])) { $updated++; }
                }
                $seen[$id] = true;
                $ids[] = $id;
            }

            $st = $this->db->prepare(
                "UPDATE capture_sessions SET status = 'committed', committed_at = :now, location_id = :loc
                  WHERE id = :s AND collection_id = :c"
            );
            $st->execute([':now' => $this->now(), ':loc' => $locationId, ':s' => $sessionId, ':c' => $this->cid]);
            $this->db->commit();
            return ['added' => $added, 'updated' => $updated, 'skipped' => $skipped, 'item_ids' => array_values(array_unique($ids))];
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    // ------------------------------------------------------------ shared lookups

    /** A cached lookup row for (kind, key), or null if there is none or a miss has expired. */
    public function lookupCache(string $kind, string $key)
    {
        $st = $this->db->prepare('SELECT * FROM lookup_cache WHERE kind = :k AND key = :key');
        $st->execute([':k' => $kind, ':key' => $key]);
        $row = $st->fetch();
        if (!$row) {
            return null;
        }
        if ((int)$row['found'] === 0 && $this->expired($row['cached_at'])) {
            return null;
        }
        return $row;
    }

    /** @param array|null $data the found record in the shared record shape (see LookupSource); null for a miss */
    public function putLookupCache(string $kind, string $key, ?array $data, ?string $raw): void
    {
        $st = $this->db->prepare(
            'INSERT INTO lookup_cache (kind, key, found, data_json, raw_json, cached_at)
             VALUES (:k, :key, :f, :d, :raw, :now)
             ON CONFLICT(kind, key) DO UPDATE SET found = excluded.found, data_json = excluded.data_json,
                raw_json = excluded.raw_json, cached_at = excluded.cached_at'
        );
        $st->execute([
            ':k' => $kind, ':key' => $key, ':f' => $data !== null ? 1 : 0,
            ':d' => $data !== null ? json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            ':raw' => $raw, ':now' => $this->now(),
        ]);
    }

    public function upcCache(string $gtin)
    {
        $st = $this->db->prepare('SELECT * FROM upc_cache WHERE gtin = :g');
        $st->execute([':g' => $gtin]);
        $row = $st->fetch();
        if (!$row) {
            return null;
        }
        if ((int)$row['found'] === 0 && $this->expired($row['cached_at'])) {
            return null;
        }
        return $row;
    }

    public function putUpcCache(string $gtin, bool $found, array $titles, array $models, string $raw): void
    {
        $st = $this->db->prepare(
            'INSERT INTO upc_cache (gtin, found, titles, raw_json, cached_at) VALUES (:g, :f, :t, :raw, :now)
             ON CONFLICT(gtin) DO UPDATE SET found = excluded.found, titles = excluded.titles,
                raw_json = excluded.raw_json, cached_at = excluded.cached_at'
        );
        $st->execute([':g' => $gtin, ':f' => $found ? 1 : 0,
            ':t' => json_encode(['titles' => $titles, 'models' => $models]), ':raw' => $raw, ':now' => $this->now()]);
    }

    public function barcodeMap(string $gtin, string $kind)
    {
        $st = $this->db->prepare('SELECT * FROM barcode_map WHERE gtin = :g AND kind = :k');
        $st->execute([':g' => $gtin, ':k' => $kind]);
        return $st->fetch() ?: null;
    }

    /** A user-confirmed mapping is never overwritten by an automatic one. */
    public function putBarcodeMap(string $gtin, string $kind, string $identifier, string $source): void
    {
        $st = $this->db->prepare(
            "INSERT INTO barcode_map (gtin, kind, identifier, source, updated_at) VALUES (:g, :k, :n, :src, :now)
             ON CONFLICT(gtin, kind) DO UPDATE SET identifier = excluded.identifier, source = excluded.source,
                updated_at = excluded.updated_at
             WHERE barcode_map.source <> 'user' OR excluded.source = 'user'"
        );
        $st->execute([':g' => $gtin, ':k' => $kind, ':n' => $identifier, ':src' => $source, ':now' => $this->now()]);
    }

    public function legoTheme(int $id)
    {
        $st = $this->db->prepare('SELECT * FROM lego_themes WHERE id = :id');
        $st->execute([':id' => $id]);
        return $st->fetch() ?: null;
    }

    public function putLegoTheme(int $id, string $name, ?int $parentId): void
    {
        $st = $this->db->prepare(
            'INSERT INTO lego_themes (id, name, parent_id) VALUES (:id, :n, :p)
             ON CONFLICT(id) DO UPDATE SET name = excluded.name, parent_id = excluded.parent_id'
        );
        $st->execute([':id' => $id, ':n' => $name, ':p' => $parentId]);
    }

    private function expired(string $cachedAt): bool
    {
        $t = strtotime($cachedAt);
        return $t === false || $t < time() - TC_MISS_TTL_DAYS * 86400;
    }

    // ------------------------------------------------------------ catalog

    public function ownedItem(string $identifier)
    {
        $st = $this->db->prepare(
            'SELECT s.id, s.quantity, l.name AS location FROM items s
               LEFT JOIN locations l ON l.id = s.location_id WHERE s.identifier = :n AND s.collection_id = :c'
        );
        $st->execute([':n' => $identifier, ':c' => $this->cid]);
        return $st->fetch() ?: null;
    }

    /** An item's details as stored in the catalog, in the shared record shape (see LookupSource). */
    public function catalogRecord(string $identifier)
    {
        $st = $this->db->prepare('SELECT identifier, title, creator, year, image_url, details FROM items WHERE identifier = :n AND collection_id = :c');
        $st->execute([':n' => $identifier, ':c' => $this->cid]);
        $r = $st->fetch();
        if (!$r) {
            return null;
        }
        $r['year'] = $r['year'] !== null ? (int)$r['year'] : null;
        $r['details'] = self::details($r['details']);
        return $r;
    }

    private const SORTS = [
        'recent' => 's.added_at DESC, s.id DESC',
        'name'   => 's.title COLLATE NOCASE ASC',
        'number' => "CAST(s.identifier AS INTEGER) ASC, s.identifier ASC",
        'year'   => 's.year IS NULL, s.year DESC, s.title COLLATE NOCASE',
    ];

    /** SQL for one of the kind's detail fields. Keys are checked against the definition's pattern. */
    private static function field(string $key): string
    {
        if (!preg_match(Kinds::FIELD_KEY, $key)) {
            throw new InvalidArgumentException('Bad field key.');
        }
        return "json_extract(s.details, '$." . $key . "')";
    }

    private function orderBy(string $sort): string
    {
        if (isset(self::SORTS[$sort])) {
            return self::SORTS[$sort];
        }
        $f = Kinds::fields($this->kind(), 'sort')[$sort] ?? null;
        if ($f === null) {
            return self::SORTS['recent'];
        }
        $x = self::field($sort);
        $nocase = $f['type'] === 'int' ? '' : ' COLLATE NOCASE';
        return $f['sort'] === 'desc'
            ? "$x IS NULL, $x$nocase DESC, s.title COLLATE NOCASE"
            : "$x IS NULL, $x$nocase ASC, s.year DESC, s.title COLLATE NOCASE";
    }

    /** @param array<string,string> $filters field key => value, for the kind's filterable fields */
    public function listItems(string $location, array $filters, string $q, string $sort, int $offset): array
    {
        $where = ['s.collection_id = :cid'];
        $p = [':cid' => $this->cid];
        if ($location === 'none') {
            $where[] = 's.location_id IS NULL';
        } elseif (ctype_digit($location) && (int)$location > 0) {
            $where[] = 's.location_id = :loc';
            $p[':loc'] = (int)$location;
        }
        $i = 0;
        foreach (Kinds::fields($this->kind(), 'filter') as $key => $f) {
            $v = $filters[$key] ?? '';
            if (is_string($v) && $v !== '') {
                $where[] = self::field($key) . " = :f$i";
                $p[":f$i"] = $v;
                $i++;
            }
        }
        if ($q !== '') {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
            $where[] = "(s.title LIKE :q1 ESCAPE '!' OR s.creator LIKE :q2 ESCAPE '!' OR s.identifier LIKE :q3 ESCAPE '!'
                         OR s.notes LIKE :q4 ESCAPE '!'
                         OR EXISTS (SELECT 1 FROM json_each(s.details) j WHERE j.type = 'text' AND j.value LIKE :q5 ESCAPE '!'))";
            $p[':q1'] = $p[':q2'] = $p[':q3'] = $p[':q4'] = $p[':q5'] = $like;
        }
        $w = 'WHERE ' . implode(' AND ', $where);
        $order = $this->orderBy($sort);

        $c = $this->db->prepare("SELECT COUNT(*) FROM items s $w");
        $c->execute($p);
        $total = (int)$c->fetchColumn();

        $st = $this->db->prepare(
            "SELECT s.*, l.name AS location FROM items s LEFT JOIN locations l ON l.id = s.location_id
             $w ORDER BY $order LIMIT :limit OFFSET :offset"
        );
        foreach ($p as $k => $v) {
            $st->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $st->bindValue(':limit', TC_PAGE_SIZE, PDO::PARAM_INT);
        $st->bindValue(':offset', $offset, PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll();
        return ['items' => $rows, 'total' => $total, 'offset' => $offset, 'has_more' => $offset + count($rows) < $total];
    }

    /** The owner's locations, with how many cards each holds here (item_count) and in all their collections (total_count). */
    public function locationsWithCounts(): array
    {
        [$where, $p] = $this->locationScope();
        $st = $this->db->prepare(
            "SELECT l.id, l.name, l.note,
                    (SELECT COUNT(*) FROM items s WHERE s.location_id = l.id AND s.collection_id = :c) AS item_count,
                    (SELECT COUNT(*) FROM items s WHERE s.location_id = l.id) AS total_count
               FROM locations l
              WHERE $where
              ORDER BY l.name COLLATE NOCASE"
        );
        $st->execute([':c' => $this->cid] + $p);
        return array_map(function ($r) {
            return ['id' => (int)$r['id'], 'name' => $r['name'], 'note' => $r['note'],
                    'item_count' => (int)$r['item_count'], 'total_count' => (int)$r['total_count']];
        }, $st->fetchAll());
    }

    /** items, copies, unassigned, plus a sum (times quantity) for each field the kind totals, e.g. pieces. */
    public function totals(): array
    {
        $sums = '';
        foreach (Kinds::fields($this->kind(), 'total') as $key => $f) {
            $sums .= ', COALESCE(SUM(COALESCE(' . self::field($key) . ', 0) * s.quantity), 0) AS "' . $key . '"';
        }
        $st = $this->db->prepare(
            "SELECT COUNT(*) AS items, COALESCE(SUM(s.quantity),0) AS copies,
                    COALESCE(SUM(CASE WHEN s.location_id IS NULL THEN 1 ELSE 0 END),0) AS unassigned $sums
               FROM items s WHERE s.collection_id = :c"
        );
        $st->execute([':c' => $this->cid]);
        return array_map('intval', $st->fetch());
    }

    /** For each filterable field: its values in this collection, with counts. */
    public function filterValues(): array
    {
        $out = [];
        foreach (Kinds::fields($this->kind(), 'filter') as $key => $f) {
            $x = self::field($key);
            $st = $this->db->prepare(
                "SELECT $x AS value, COUNT(*) AS item_count FROM items s
                  WHERE s.collection_id = :c AND COALESCE($x, '') <> ''
                  GROUP BY 1 ORDER BY 1 COLLATE NOCASE"
            );
            $st->execute([':c' => $this->cid]);
            $out[$key] = array_map(function ($r) {
                return ['value' => (string)$r['value'], 'item_count' => (int)$r['item_count']];
            }, $st->fetchAll());
        }
        return $out;
    }

    public function getItem(int $id)
    {
        $st = $this->db->prepare('SELECT s.*, l.name AS location FROM items s LEFT JOIN locations l ON l.id = s.location_id WHERE s.id = :id AND s.collection_id = :c');
        $st->execute([':id' => $id, ':c' => $this->cid]);
        return $st->fetch() ?: null;
    }

    /** @param array<string,mixed> $fields already validated; keys from a fixed list */
    public function updateItem(int $id, array $fields): bool
    {
        $allowed = ['quantity', 'location_id', 'condition', 'notes', 'title', 'creator', 'year'];
        $sets = [];
        $p = [':id' => $id, ':now' => $this->now(), ':c' => $this->cid];
        foreach ($allowed as $f) {
            if (array_key_exists($f, $fields)) {
                $sets[] = "\"$f\" = :$f";
                $p[":$f"] = $fields[$f];
            }
        }
        if (!$sets) {
            return true;
        }
        $st = $this->db->prepare('UPDATE items SET ' . implode(', ', $sets) . ', updated_at = :now WHERE id = :id AND collection_id = :c');
        $st->execute($p);
        return $st->rowCount() > 0;
    }

    public function deleteItem(int $id): bool
    {
        $st = $this->db->prepare('DELETE FROM items WHERE id = :id AND collection_id = :c');
        $st->execute([':id' => $id, ':c' => $this->cid]);
        return $st->rowCount() > 0;
    }

    public function locationExists(int $id): bool
    {
        [$where, $p] = $this->locationScope();
        $st = $this->db->prepare("SELECT 1 FROM locations l WHERE l.id = :id AND $where");
        $st->execute([':id' => $id] + $p);
        return (bool)$st->fetchColumn();
    }

    public function locationNameTaken(string $name, int $exceptId = 0): bool
    {
        [$where, $p] = $this->locationScope();
        $st = $this->db->prepare("SELECT 1 FROM locations l WHERE $where AND l.name = :n COLLATE NOCASE AND l.id <> :x");
        $st->execute([':n' => $name, ':x' => $exceptId] + $p);
        return (bool)$st->fetchColumn();
    }

    public function createLocation(string $name, ?string $note): int
    {
        $owner = $this->ownerId();
        $st = $this->db->prepare('INSERT INTO locations (owner_user_id, collection_id, name, note) VALUES (:o, :c, :n, :note)');
        $st->execute([':o' => $owner, ':c' => $owner === null ? $this->cid : null, ':n' => $name, ':note' => $note]);
        return (int)$this->db->lastInsertId();
    }

    public function updateLocation(int $id, string $name, ?string $note): bool
    {
        if (!$this->locationExists($id)) {
            return false;
        }
        $st = $this->db->prepare('UPDATE locations SET name = :n, note = :note WHERE id = :id');
        $st->execute([':n' => $name, ':note' => $note, ':id' => $id]);
        return $st->rowCount() > 0 || $this->locationExists($id);
    }

    /** Cards in the location, in every collection that uses it, become unassigned; they are never deleted. */
    public function deleteLocation(int $id): int
    {
        if (!$this->locationExists($id)) {
            return 0;
        }
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('UPDATE items SET location_id = NULL WHERE location_id = :id');
            $st->execute([':id' => $id]);
            $moved = $st->rowCount();
            $this->db->prepare('UPDATE capture_sessions SET location_id = NULL WHERE location_id = :id')->execute([':id' => $id]);
            $this->db->prepare('DELETE FROM locations WHERE id = :id')->execute([':id' => $id]);
            $this->db->commit();
            return $moved;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * The whole collection as spreadsheet rows. Columns follow the kind: its identifier
     * (if it has one), name, maker (if it has one), year, its fields, then the shared
     * columns. For LEGO that is exactly the export from before kinds existed.
     * @return array{header:string[],rows:array[]}
     */
    public function export(): array
    {
        $def = Kinds::get($this->kind());
        $w = $def['words'];
        $header = [];
        $cols = [];
        if ($w['identifier'] !== null) {
            $header[] = $w['identifier'];
            $cols[] = 's.identifier';
        }
        $header[] = $w['title'];
        $cols[] = 's.title';
        if ($w['creator'] !== null) {
            $header[] = $w['creator'];
            $cols[] = 's.creator';
        }
        $header[] = 'Year';
        $cols[] = 's.year';
        foreach ($def['fields'] as $f) {
            $header[] = $f['label'];
            $cols[] = self::field($f['key']);
        }
        array_push($header, 'Quantity', 'Location', 'Condition', 'Notes', 'Barcode', 'Added');
        array_push($cols, 's.quantity', 'l.name', 's.condition', 's.notes', 's.barcode', 's.added_at');
        // Numbered kinds like LEGO read best in number order; the rest by title.
        $order = $def['display_id'] === 'strip_variant'
            ? 'CAST(s.identifier AS INTEGER), s.identifier, s.title COLLATE NOCASE'
            : 's.title COLLATE NOCASE, s.id';
        $st = $this->db->prepare(
            'SELECT ' . implode(', ', $cols) . '
               FROM items s LEFT JOIN locations l ON l.id = s.location_id
              WHERE s.collection_id = :c
              ORDER BY ' . $order
        );
        $st->execute([':c' => $this->cid]);
        return ['header' => $header, 'rows' => $st->fetchAll(PDO::FETCH_NUM)];
    }
}
