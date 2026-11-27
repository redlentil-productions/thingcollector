<?php

/**
 * Every inventory SQL statement. One instance works on one collection: every
 * query on sets, locations and batches is limited to $this->cid, so one
 * person's request can never read or change another collection.
 */
final class InventoryRepository
{
    /** @var PDO */
    private $db;
    /** @var int */
    private $cid;

    public function __construct(PDO $db, int $collectionId)
    {
        $this->db = $db;
        $this->cid = $collectionId;
    }

    private function now(): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z');
    }

    // ------------------------------------------------------------ sessions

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

    public function countItems(int $sessionId): int
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM capture_items WHERE session_id = :s');
        $st->execute([':s' => $sessionId]);
        return (int)$st->fetchColumn();
    }

    public function sessionItems(int $sessionId): array
    {
        $st = $this->db->prepare(
            "SELECT i.*, s.id AS owned_id, s.quantity AS owned_qty, l.name AS owned_location
               FROM capture_items i
               LEFT JOIN sets s ON s.set_num = i.set_num AND s.collection_id = :c
               LEFT JOIN locations l ON l.id = s.location_id
              WHERE i.session_id = :s AND i.status <> 'duplicate'
              ORDER BY i.id DESC"
        );
        $st->execute([':s' => $sessionId, ':c' => $this->cid]);
        return $st->fetchAll();
    }

    // ------------------------------------------------------------ staged items

    public function activeItemByKey(int $sessionId, string $key)
    {
        $st = $this->db->prepare(
            "SELECT * FROM capture_items WHERE session_id = :s AND item_key = :k
                AND status IN ('pending','found','not_found') ORDER BY id LIMIT 1"
        );
        $st->execute([':s' => $sessionId, ':k' => $key]);
        return $st->fetch() ?: null;
    }

    public function foundItemBySetNum(int $sessionId, string $setNum, int $exceptId)
    {
        $st = $this->db->prepare(
            "SELECT * FROM capture_items WHERE session_id = :s AND set_num = :n
                AND status = 'found' AND id <> :x ORDER BY id LIMIT 1"
        );
        $st->execute([':s' => $sessionId, ':n' => $setNum, ':x' => $exceptId]);
        return $st->fetch() ?: null;
    }

    public function item(int $id)
    {
        $st = $this->db->prepare(
            'SELECT i.* FROM capture_items i JOIN capture_sessions c ON c.id = i.session_id
              WHERE i.id = :id AND c.collection_id = :c'
        );
        $st->execute([':id' => $id, ':c' => $this->cid]);
        return $st->fetch() ?: null;
    }

    public function insertItem(int $sessionId, string $raw, string $kind, string $key, string $source, string $status, int $qty, ?string $message = null): int
    {
        $st = $this->db->prepare(
            'INSERT INTO capture_items (session_id, raw_value, kind, item_key, source, status, qty, message)
             VALUES (:s, :r, :k, :key, :src, :st, :q, :m)'
        );
        $st->execute([':s' => $sessionId, ':r' => $raw, ':k' => $kind, ':key' => $key,
            ':src' => $source, ':st' => $status, ':q' => $qty, ':m' => $message]);
        return (int)$this->db->lastInsertId();
    }

    /** Write a lookup result onto a staged item. */
    public function resolveItem(int $id, array $r): void
    {
        $st = $this->db->prepare(
            'UPDATE capture_items SET status = :st, set_num = :n, match_source = :ms, name = :name,
                    year = :y, theme = :t, subtheme = :sub, num_parts = :p, image_url = :img,
                    upc_title = :ut, message = :msg, resolved_at = :now
              WHERE id = :id'
        );
        $st->execute([
            ':st' => $r['status'], ':n' => $r['set_num'] ?? null, ':ms' => $r['match_source'] ?? null,
            ':name' => $r['name'] ?? null, ':y' => $r['year'] ?? null, ':t' => $r['theme'] ?? null,
            ':sub' => $r['subtheme'] ?? null, ':p' => $r['num_parts'] ?? null, ':img' => $r['image_url'] ?? null,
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

    public function setItemQty(int $id, int $qty): void
    {
        $st = $this->db->prepare(
            'UPDATE capture_items SET qty = :q WHERE id = :id
                AND session_id IN (SELECT id FROM capture_sessions WHERE collection_id = :c)'
        );
        $st->execute([':q' => $qty, ':id' => $id, ':c' => $this->cid]);
    }

    public function deleteItem(int $id): void
    {
        $st = $this->db->prepare(
            'DELETE FROM capture_items WHERE id = :id
                AND session_id IN (SELECT id FROM capture_sessions WHERE collection_id = :c)'
        );
        $st->execute([':id' => $id, ':c' => $this->cid]);
    }

    // ------------------------------------------------------------ commit

    /**
     * One transaction. New sets are inserted with the staged quantity; sets already
     * owned get the staged quantity added (default 0 for those, so re-scans are safe)
     * and move to the chosen location (never off one).
     */
    public function commitSession(int $sessionId, ?int $locationId): array
    {
        $this->db->beginTransaction();
        try {
            $items = $this->db->prepare("SELECT * FROM capture_items WHERE session_id = :s ORDER BY id");
            $items->execute([':s' => $sessionId]);
            $rows = $items->fetchAll();

            $find = $this->db->prepare('SELECT id FROM sets WHERE set_num = :n AND collection_id = :c');
            $ins = $this->db->prepare(
                'INSERT INTO sets (collection_id, set_num, name, year, theme, subtheme, num_parts, image_url, barcode, quantity, location_id, session_id)
                 VALUES (:c, :n, :name, :y, :t, :sub, :p, :img, :bc, :q, :loc, :s)'
            );
            $upd = $this->db->prepare(
                'UPDATE sets SET quantity = quantity + :q,
                        location_id = COALESCE(:loc, location_id),
                        barcode = COALESCE(barcode, :bc),
                        updated_at = :now
                  WHERE id = :id'
            );

            $added = 0; $updated = 0; $skipped = 0; $ids = [];
            $seen = []; // merge two staged rows that resolved to the same set
            foreach ($rows as $r) {
                if ($r['status'] !== 'found' || empty($r['set_num'])) {
                    $skipped++;
                    continue;
                }
                $qty = (int)$r['qty'];
                $barcode = $r['kind'] === 'barcode' ? $r['item_key'] : null;
                $find->execute([':n' => $r['set_num'], ':c' => $this->cid]);
                $existing = $find->fetchColumn();
                if ($existing === false) {
                    if ($qty < 1) { $skipped++; continue; }
                    $ins->execute([
                        ':c' => $this->cid, ':n' => $r['set_num'], ':name' => $r['name'] ?: $r['set_num'], ':y' => $r['year'],
                        ':t' => $r['theme'], ':sub' => $r['subtheme'], ':p' => $r['num_parts'],
                        ':img' => $r['image_url'], ':bc' => $barcode, ':q' => $qty,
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
            return ['added' => $added, 'updated' => $updated, 'skipped' => $skipped, 'set_ids' => array_values(array_unique($ids))];
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    // ------------------------------------------------------------ caches

    public function setCache(string $setNum)
    {
        $st = $this->db->prepare('SELECT * FROM set_cache WHERE set_num = :n');
        $st->execute([':n' => $setNum]);
        $row = $st->fetch();
        if (!$row) {
            return null;
        }
        if ((int)$row['found'] === 0 && $this->expired($row['cached_at'])) {
            return null;
        }
        return $row;
    }

    public function putSetCache(string $setNum, array $d): void
    {
        $st = $this->db->prepare(
            'INSERT INTO set_cache (set_num, found, name, year, theme, subtheme, num_parts, image_url, raw_json, cached_at)
             VALUES (:n, :f, :name, :y, :t, :sub, :p, :img, :raw, :now)
             ON CONFLICT(set_num) DO UPDATE SET found = excluded.found, name = excluded.name, year = excluded.year,
                theme = excluded.theme, subtheme = excluded.subtheme, num_parts = excluded.num_parts,
                image_url = excluded.image_url, raw_json = excluded.raw_json, cached_at = excluded.cached_at'
        );
        $st->execute([
            ':n' => $setNum, ':f' => !empty($d['found']) ? 1 : 0, ':name' => $d['name'] ?? null,
            ':y' => $d['year'] ?? null, ':t' => $d['theme'] ?? null, ':sub' => $d['subtheme'] ?? null,
            ':p' => $d['num_parts'] ?? null, ':img' => $d['image_url'] ?? null,
            ':raw' => $d['raw_json'] ?? null, ':now' => $this->now(),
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

    public function barcodeMap(string $gtin)
    {
        $st = $this->db->prepare('SELECT * FROM barcode_map WHERE gtin = :g');
        $st->execute([':g' => $gtin]);
        return $st->fetch() ?: null;
    }

    /** A user-confirmed mapping is never overwritten by an automatic one. */
    public function putBarcodeMap(string $gtin, string $setNum, string $source): void
    {
        $st = $this->db->prepare(
            "INSERT INTO barcode_map (gtin, set_num, source, updated_at) VALUES (:g, :n, :src, :now)
             ON CONFLICT(gtin) DO UPDATE SET set_num = excluded.set_num, source = excluded.source,
                updated_at = excluded.updated_at
             WHERE barcode_map.source <> 'user' OR excluded.source = 'user'"
        );
        $st->execute([':g' => $gtin, ':n' => $setNum, ':src' => $source, ':now' => $this->now()]);
    }

    public function theme(int $id)
    {
        $st = $this->db->prepare('SELECT * FROM themes WHERE id = :id');
        $st->execute([':id' => $id]);
        return $st->fetch() ?: null;
    }

    public function putTheme(int $id, string $name, ?int $parentId): void
    {
        $st = $this->db->prepare(
            'INSERT INTO themes (id, name, parent_id) VALUES (:id, :n, :p)
             ON CONFLICT(id) DO UPDATE SET name = excluded.name, parent_id = excluded.parent_id'
        );
        $st->execute([':id' => $id, ':n' => $name, ':p' => $parentId]);
    }

    private function expired(string $cachedAt): bool
    {
        $t = strtotime($cachedAt);
        return $t === false || $t < time() - BRICKSCAN_MISS_TTL_DAYS * 86400;
    }

    // ------------------------------------------------------------ inventory

    public function ownedSet(string $setNum)
    {
        $st = $this->db->prepare(
            'SELECT s.id, s.quantity, l.name AS location FROM sets s
               LEFT JOIN locations l ON l.id = s.location_id WHERE s.set_num = :n AND s.collection_id = :c'
        );
        $st->execute([':n' => $setNum, ':c' => $this->cid]);
        return $st->fetch() ?: null;
    }

    /** Set details as stored in the inventory, in the Resolver's shape. */
    public function inventoryDetails(string $setNum)
    {
        $st = $this->db->prepare('SELECT set_num, name, year, theme, subtheme, num_parts, image_url FROM sets WHERE set_num = :n AND collection_id = :c');
        $st->execute([':n' => $setNum, ':c' => $this->cid]);
        $r = $st->fetch();
        if (!$r) {
            return null;
        }
        $r['year'] = $r['year'] !== null ? (int)$r['year'] : null;
        $r['num_parts'] = $r['num_parts'] !== null ? (int)$r['num_parts'] : null;
        return $r;
    }

    private const SORTS = [
        'recent' => 's.added_at DESC, s.id DESC',
        'name'   => 's.name COLLATE NOCASE ASC',
        'number' => "CAST(s.set_num AS INTEGER) ASC, s.set_num ASC",
        'year'   => 's.year IS NULL, s.year DESC, s.name COLLATE NOCASE',
        'theme'  => "s.theme IS NULL, s.theme COLLATE NOCASE, s.year DESC, s.name COLLATE NOCASE",
        'pieces' => 's.num_parts IS NULL, s.num_parts DESC',
    ];

    public function listSets(string $location, string $theme, string $q, string $sort, int $offset): array
    {
        $where = ['s.collection_id = :cid'];
        $p = [':cid' => $this->cid];
        if ($location === 'none') {
            $where[] = 's.location_id IS NULL';
        } elseif (ctype_digit($location) && (int)$location > 0) {
            $where[] = 's.location_id = :loc';
            $p[':loc'] = (int)$location;
        }
        if ($theme !== '') {
            $where[] = 's.theme = :theme';
            $p[':theme'] = $theme;
        }
        if ($q !== '') {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
            $where[] = "(s.name LIKE :q1 ESCAPE '!' OR s.theme LIKE :q2 ESCAPE '!' OR s.subtheme LIKE :q3 ESCAPE '!' OR s.set_num LIKE :q4 ESCAPE '!' OR s.notes LIKE :q5 ESCAPE '!')";
            $p[':q1'] = $p[':q2'] = $p[':q3'] = $p[':q4'] = $p[':q5'] = $like;
        }
        $w = 'WHERE ' . implode(' AND ', $where);
        $order = self::SORTS[$sort] ?? self::SORTS['recent'];

        $c = $this->db->prepare("SELECT COUNT(*) FROM sets s $w");
        $c->execute($p);
        $total = (int)$c->fetchColumn();

        $st = $this->db->prepare(
            "SELECT s.*, l.name AS location FROM sets s LEFT JOIN locations l ON l.id = s.location_id
             $w ORDER BY $order LIMIT :limit OFFSET :offset"
        );
        foreach ($p as $k => $v) {
            $st->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $st->bindValue(':limit', BRICKSCAN_PAGE_SIZE, PDO::PARAM_INT);
        $st->bindValue(':offset', $offset, PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll();
        return ['sets' => $rows, 'total' => $total, 'offset' => $offset, 'has_more' => $offset + count($rows) < $total];
    }

    public function locationsWithCounts(): array
    {
        $st = $this->db->prepare(
            'SELECT l.id, l.name, l.note, COUNT(s.id) AS set_count
               FROM locations l LEFT JOIN sets s ON s.location_id = l.id
              WHERE l.collection_id = :c
              GROUP BY l.id ORDER BY l.name COLLATE NOCASE'
        );
        $st->execute([':c' => $this->cid]);
        return $st->fetchAll();
    }

    public function totals(): array
    {
        $st = $this->db->prepare(
            'SELECT COUNT(*) AS sets, COALESCE(SUM(quantity),0) AS copies,
                    COALESCE(SUM(COALESCE(num_parts,0) * quantity),0) AS pieces,
                    COALESCE(SUM(CASE WHEN location_id IS NULL THEN 1 ELSE 0 END),0) AS unassigned
               FROM sets WHERE collection_id = :c'
        );
        $st->execute([':c' => $this->cid]);
        $r = $st->fetch();
        return array_map('intval', $r);
    }

    public function themeList(): array
    {
        $st = $this->db->prepare(
            "SELECT theme, COUNT(*) AS set_count FROM sets WHERE collection_id = :c AND theme IS NOT NULL AND theme <> ''
              GROUP BY theme ORDER BY theme COLLATE NOCASE"
        );
        $st->execute([':c' => $this->cid]);
        return $st->fetchAll();
    }

    public function getSet(int $id)
    {
        $st = $this->db->prepare('SELECT s.*, l.name AS location FROM sets s LEFT JOIN locations l ON l.id = s.location_id WHERE s.id = :id AND s.collection_id = :c');
        $st->execute([':id' => $id, ':c' => $this->cid]);
        return $st->fetch() ?: null;
    }

    /** @param array<string,mixed> $fields already validated; keys from a fixed list */
    public function updateSet(int $id, array $fields): bool
    {
        $allowed = ['quantity', 'location_id', 'condition', 'notes', 'name'];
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
        $st = $this->db->prepare('UPDATE sets SET ' . implode(', ', $sets) . ', updated_at = :now WHERE id = :id AND collection_id = :c');
        $st->execute($p);
        return $st->rowCount() > 0;
    }

    public function deleteSet(int $id): bool
    {
        $st = $this->db->prepare('DELETE FROM sets WHERE id = :id AND collection_id = :c');
        $st->execute([':id' => $id, ':c' => $this->cid]);
        return $st->rowCount() > 0;
    }

    public function locationExists(int $id): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM locations WHERE id = :id AND collection_id = :c');
        $st->execute([':id' => $id, ':c' => $this->cid]);
        return (bool)$st->fetchColumn();
    }

    public function locationNameTaken(string $name, int $exceptId = 0): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM locations WHERE collection_id = :c AND name = :n COLLATE NOCASE AND id <> :x');
        $st->execute([':c' => $this->cid, ':n' => $name, ':x' => $exceptId]);
        return (bool)$st->fetchColumn();
    }

    public function createLocation(string $name, ?string $note): int
    {
        $st = $this->db->prepare('INSERT INTO locations (collection_id, name, note) VALUES (:c, :n, :note)');
        $st->execute([':c' => $this->cid, ':n' => $name, ':note' => $note]);
        return (int)$this->db->lastInsertId();
    }

    public function updateLocation(int $id, string $name, ?string $note): bool
    {
        $st = $this->db->prepare('UPDATE locations SET name = :n, note = :note WHERE id = :id AND collection_id = :c');
        $st->execute([':n' => $name, ':note' => $note, ':id' => $id, ':c' => $this->cid]);
        return $st->rowCount() > 0 || $this->locationExists($id);
    }

    /** Sets in the location become unassigned; they are never deleted. */
    public function deleteLocation(int $id): int
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('UPDATE sets SET location_id = NULL WHERE location_id = :id AND collection_id = :c');
            $st->execute([':id' => $id, ':c' => $this->cid]);
            $moved = $st->rowCount();
            $this->db->prepare('DELETE FROM locations WHERE id = :id AND collection_id = :c')->execute([':id' => $id, ':c' => $this->cid]);
            $this->db->commit();
            return $moved;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function exportRows(): array
    {
        $st = $this->db->prepare(
            'SELECT s.set_num, s.name, s.year, s.theme, s.subtheme, s.num_parts, s.quantity,
                    l.name AS location, s.condition, s.notes, s.barcode, s.added_at
               FROM sets s LEFT JOIN locations l ON l.id = s.location_id
              WHERE s.collection_id = :c
              ORDER BY CAST(s.set_num AS INTEGER), s.set_num'
        );
        $st->execute([':c' => $this->cid]);
        return $st->fetchAll();
    }
}
