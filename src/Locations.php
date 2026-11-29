<?php

/**
 * Locations as one person sees them. Every location SQL statement lives here.
 *
 * Locations nest (House > Living room > Bookcase). Every place in a tree belongs to the
 * tree's owner. Sharing a place shares everything inside it, and the people it's shared
 * with see every thing kept there, from every collection and every owner. They can add
 * places inside it (which belong to its owner) and put their things in it; only the owner
 * renames, moves, deletes or shares it. Members suggest those changes instead.
 *
 * A thing stays in its collection wherever it is: seeing it in a shared place doesn't let
 * anyone change it unless they're in its collection.
 */
final class Locations
{
    const MAX_DEPTH = 4;
    const MAX_MEMBERS = 25;

    /** @var PDO */
    private $db;
    /** @var int */
    private $uid;
    /** @var array<int,array>|null visible locations by id, cached per request */
    private $visible = null;

    public function __construct(PDO $db, int $userId)
    {
        $this->db = $db;
        $this->uid = $userId;
    }

    private function now(): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z');
    }

    private function forget(): void
    {
        $this->visible = null;
    }

    // ------------------------------------------------------------ what this person can see

    /** Every location this person can see: their own trees, and everything inside places shared with them. */
    public function visible(): array
    {
        if ($this->visible === null) {
            $st = $this->db->prepare(
                'WITH RECURSIVE vis(id) AS (
                    SELECT id FROM locations WHERE owner_user_id = :u1
                    UNION SELECT location_id FROM location_members WHERE user_id = :u2
                    UNION SELECT l.id FROM locations l JOIN vis ON l.parent_id = vis.id
                 )
                 SELECT l.id, l.owner_user_id, l.parent_id, l.name, l.note, l.created_at
                   FROM locations l WHERE l.id IN (SELECT id FROM vis)
                  ORDER BY l.name COLLATE NOCASE, l.id'
            );
            $st->execute([':u1' => $this->uid, ':u2' => $this->uid]);
            $this->visible = [];
            foreach ($st->fetchAll() as $r) {
                $r['id'] = (int)$r['id'];
                $r['owner_user_id'] = (int)$r['owner_user_id'];
                $r['parent_id'] = $r['parent_id'] !== null ? (int)$r['parent_id'] : null;
                $this->visible[$r['id']] = $r;
            }
        }
        return $this->visible;
    }

    public function canSee(int $id): bool
    {
        return isset($this->visible()[$id]);
    }

    /** 'owner', 'member' (shared with them, directly or through a place it's in), or null. */
    public function role(int $id): ?string
    {
        $l = $this->visible()[$id] ?? null;
        if ($l === null) {
            return null;
        }
        return $l['owner_user_id'] === $this->uid ? 'owner' : 'member';
    }

    public function get(int $id): ?array
    {
        return $this->visible()[$id] ?? null;
    }

    /** The place and the places it's in, from the place itself up to the top. Regardless of who can see them. */
    private function chain(int $id): array
    {
        $st = $this->db->prepare(
            'WITH RECURSIVE up(id, parent_id, name, owner_user_id, n) AS (
                SELECT id, parent_id, name, owner_user_id, 0 FROM locations WHERE id = :id
                UNION ALL SELECT l.id, l.parent_id, l.name, l.owner_user_id, up.n + 1 FROM locations l JOIN up ON l.id = up.parent_id
             ) SELECT id, parent_id, name, owner_user_id FROM up ORDER BY n'
        );
        $st->execute([':id' => $id]);
        return array_map(function ($r) {
            return ['id' => (int)$r['id'], 'parent_id' => $r['parent_id'] !== null ? (int)$r['parent_id'] : null,
                    'name' => $r['name'], 'owner_user_id' => (int)$r['owner_user_id']];
        }, $st->fetchAll());
    }

    /** The place's ids and every place inside it, at any depth. */
    public function subtree(int $id): array
    {
        $st = $this->db->prepare(
            'WITH RECURSIVE down(id) AS (SELECT :id UNION SELECT l.id FROM locations l JOIN down ON l.parent_id = down.id)
             SELECT id FROM down'
        );
        $st->execute([':id' => $id]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** 1 for a top-level place. */
    private function depth(int $id): int
    {
        return count($this->chain($id));
    }

    /** How many levels sit below the place: 0 when nothing is inside it. */
    private function height(int $id): int
    {
        $st = $this->db->prepare(
            'WITH RECURSIVE down(id, n) AS (SELECT :id, 0 UNION ALL SELECT l.id, down.n + 1 FROM locations l JOIN down ON l.parent_id = down.id)
             SELECT MAX(n) FROM down'
        );
        $st->execute([':id' => $id]);
        return (int)$st->fetchColumn();
    }

    private function user(int $id): array
    {
        $st = $this->db->prepare('SELECT id, email, name, picture FROM users WHERE id = :id');
        $st->execute([':id' => $id]);
        $u = $st->fetch() ?: ['id' => $id, 'email' => '', 'name' => null, 'picture' => null];
        return ['id' => (int)$u['id'], 'email' => $u['email'], 'name' => $u['name'], 'picture' => $u['picture']];
    }

    /**
     * The tree for the Locations screen, flat: each visible place with its parent (null at
     * the top of what this person sees), owner, the number of things directly in it, whether
     * anyone besides its owner can see it, and (for the owner) open suggestions.
     */
    public function tree(): array
    {
        $vis = $this->visible();
        if (!$vis) {
            return [];
        }
        $ids = implode(',', array_keys($vis)); // integers from the database
        $counts = [];
        foreach ($this->db->query("SELECT location_id, COUNT(*) AS n FROM items WHERE location_id IN ($ids) GROUP BY location_id") as $r) {
            $counts[(int)$r['location_id']] = (int)$r['n'];
        }
        $direct = [];
        foreach ($this->db->query("SELECT location_id, COUNT(*) AS n FROM location_members WHERE location_id IN ($ids) GROUP BY location_id") as $r) {
            $direct[(int)$r['location_id']] = (int)$r['n'];
        }
        $sugg = [];
        foreach ($this->db->query("SELECT location_id, COUNT(*) AS n FROM location_suggestions WHERE status = 'open' AND location_id IN ($ids) GROUP BY location_id") as $r) {
            $sugg[(int)$r['location_id']] = (int)$r['n'];
        }
        $owners = [];
        $out = [];
        // A place is shared when it, or a place it's in, has members. Parents can be outside
        // what this person sees, so walk the real chain once per top of their view.
        $sharedAbove = [];
        foreach ($vis as $id => $l) {
            if ($l['parent_id'] !== null && !isset($vis[$l['parent_id']])) {
                $above = false;
                foreach (array_slice($this->chain($id), 1) as $a) {
                    if (!empty($direct[$a['id']]) || $this->memberCount($a['id']) > 0) {
                        $above = true;
                        break;
                    }
                }
                $sharedAbove[$id] = $above;
            }
        }
        $isShared = function (int $id) use (&$isShared, $vis, $direct, $sharedAbove) {
            if (!empty($direct[$id])) {
                return true;
            }
            $p = $vis[$id]['parent_id'];
            if ($p === null) {
                return false;
            }
            return isset($vis[$p]) ? $isShared($p) : ($sharedAbove[$id] ?? false);
        };
        foreach ($vis as $id => $l) {
            $o = $l['owner_user_id'];
            if (!isset($owners[$o])) {
                $owners[$o] = $this->user($o);
            }
            $mine = $o === $this->uid;
            $out[] = [
                'id' => $id,
                'name' => $l['name'],
                'note' => $l['note'],
                'parent_id' => ($l['parent_id'] !== null && isset($vis[$l['parent_id']])) ? $l['parent_id'] : null,
                'owner' => $owners[$o],
                'role' => $mine ? 'owner' : 'member',
                'item_count' => $counts[$id] ?? 0,
                'shared' => $isShared($id) || !$mine,
                'suggestions' => $mine ? ($sugg[$id] ?? 0) : 0,
            ];
        }
        return $out;
    }

    private function memberCount(int $id): int
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM location_members WHERE location_id = :id');
        $st->execute([':id' => $id]);
        return (int)$st->fetchColumn();
    }

    /** "House › Living room": the place and the places it's in that this person can see, top first. */
    public function path(int $id): array
    {
        $out = [];
        foreach ($this->chain($id) as $a) {
            if (!$this->canSee($a['id'])) {
                break;
            }
            array_unshift($out, ['id' => $a['id'], 'name' => $a['name']]);
        }
        return $out;
    }

    /**
     * Who has access: the owner, people it's shared with directly (including invites not
     * yet accepted), and people who have it through a place it's in.
     */
    public function access(int $id): array
    {
        $chain = $this->chain($id);
        $owner = $this->user($chain[0]['owner_user_id']);
        $st = $this->db->prepare(
            'SELECT m.id, m.email, m.user_id, m.added_at, u.name, u.picture
               FROM location_members m LEFT JOIN users u ON u.id = m.user_id
              WHERE m.location_id = :id ORDER BY m.email COLLATE NOCASE'
        );
        $fmt = function ($r) {
            return ['member_id' => (int)$r['id'], 'email' => $r['email'], 'user_id' => $r['user_id'] !== null ? (int)$r['user_id'] : null,
                    'name' => $r['name'], 'picture' => $r['picture'], 'pending' => $r['user_id'] === null, 'added_at' => $r['added_at']];
        };
        $direct = [];
        $via = [];
        foreach ($chain as $i => $a) {
            $st->execute([':id' => $a['id']]);
            foreach ($st->fetchAll() as $r) {
                if ($i === 0) {
                    $direct[] = $fmt($r);
                } else {
                    $via[] = $fmt($r) + ['via' => ['id' => $a['id'], 'name' => $a['name']]];
                }
            }
        }
        return ['owner' => $owner, 'direct' => $direct, 'via' => $via];
    }

    // ------------------------------------------------------------ changing places

    private function nameTaken(int $ownerId, ?int $parentId, string $name, int $exceptId = 0): bool
    {
        $st = $this->db->prepare(
            'SELECT 1 FROM locations WHERE owner_user_id = :o AND IFNULL(parent_id, 0) = CAST(:p AS INTEGER) AND name = :n COLLATE NOCASE AND id <> :x'
        );
        $st->execute([':o' => $ownerId, ':p' => $parentId ?? 0, ':n' => $name, ':x' => $exceptId]);
        return (bool)$st->fetchColumn();
    }

    /** "Shelf", or "Shelf (2)" and so on when the name is taken at that level. */
    private function freeName(int $ownerId, ?int $parentId, string $name, int $exceptId = 0): string
    {
        $try = $name;
        for ($n = 2; $this->nameTaken($ownerId, $parentId, $try, $exceptId); $n++) {
            $try = $name . ' (' . $n . ')';
        }
        return $try;
    }

    private function where(?int $parentId): string
    {
        if ($parentId === null) {
            return 'at the top level';
        }
        $p = $this->chain($parentId)[0] ?? null;
        return 'in ' . ($p ? $p['name'] : 'that place');
    }

    /**
     * A new place, at the top level (theirs) or inside a place they can see (it belongs to
     * that place's owner, like the rest of the tree).
     * @throws LocationError
     */
    public function create(string $name, ?string $note, ?int $parentId): int
    {
        $owner = $this->uid;
        if ($parentId !== null) {
            $p = $this->get($parentId);
            if ($p === null) {
                throw new LocationError('That place doesn\'t exist, or isn\'t shared with you.', 404);
            }
            if ($this->depth($parentId) >= self::MAX_DEPTH) {
                throw new LocationError('Places can be ' . self::MAX_DEPTH . ' levels deep at most, and ' . $p['name'] . ' is already ' . self::MAX_DEPTH . ' deep.', 400);
            }
            $owner = $p['owner_user_id'];
        }
        if ($this->nameTaken($owner, $parentId, $name)) {
            throw new LocationError('There\'s already a ' . $name . ' ' . $this->where($parentId) . '.', 409);
        }
        $st = $this->db->prepare('INSERT INTO locations (owner_user_id, parent_id, name, note) VALUES (:o, :p, :n, :note)');
        $st->execute([':o' => $owner, ':p' => $parentId, ':n' => $name, ':note' => $note]);
        $this->forget();
        return (int)$this->db->lastInsertId();
    }

    /** @throws LocationError */
    private function requireOwner(int $id): array
    {
        $l = $this->get($id);
        if ($l === null) {
            throw new LocationError('That place doesn\'t exist, or isn\'t shared with you.', 404);
        }
        if ($l['owner_user_id'] !== $this->uid) {
            throw new LocationError('Only its owner can do that. You can suggest it instead.', 403);
        }
        return $l;
    }

    /** @throws LocationError */
    public function update(int $id, string $name, ?string $note): void
    {
        $l = $this->requireOwner($id);
        if ($this->nameTaken($l['owner_user_id'], $l['parent_id'], $name, $id)) {
            throw new LocationError('There\'s already a ' . $name . ' ' . $this->where($l['parent_id']) . '.', 409);
        }
        $this->db->prepare('UPDATE locations SET name = :n, note = :note WHERE id = :id')->execute([':n' => $name, ':note' => $note, ':id' => $id]);
        $this->forget();
    }

    /**
     * Move a place, with everything inside it, into another of the owner's places or to the
     * top level. Not into itself or a place inside it, and not deeper than MAX_DEPTH.
     * @throws LocationError
     */
    public function move(int $id, ?int $parentId): void
    {
        $l = $this->requireOwner($id);
        if ($parentId === $l['parent_id']) {
            return;
        }
        if ($parentId !== null) {
            $p = $this->get($parentId);
            if ($p === null || $p['owner_user_id'] !== $l['owner_user_id']) {
                throw new LocationError('A place can only move into another of its owner\'s places.', 400);
            }
            if (in_array($parentId, $this->subtree($id), true)) {
                throw new LocationError('A place can\'t go inside itself, or inside a place that\'s in it.', 400);
            }
            if ($this->depth($parentId) + 1 + $this->height($id) > self::MAX_DEPTH) {
                throw new LocationError('That would make places more than ' . self::MAX_DEPTH . ' levels deep.', 400);
            }
        }
        if ($this->nameTaken($l['owner_user_id'], $parentId, $l['name'], $id)) {
            throw new LocationError('There\'s already a ' . $l['name'] . ' ' . $this->where($parentId) . '.', 409);
        }
        $this->db->prepare('UPDATE locations SET parent_id = :p WHERE id = :id')->execute([':p' => $parentId, ':id' => $id]);
        $this->forget();
    }

    /**
     * Delete a place. The places inside it move up a level with everything in them (renamed
     * "Shelf (2)" if the name is taken there); things directly in it keep their collection
     * and lose their location.
     * @return array{moved_up:int, unassigned:int}
     * @throws LocationError
     */
    public function delete(int $id): array
    {
        $l = $this->requireOwner($id);
        $this->db->beginTransaction();
        try {
            $kids = $this->db->prepare('SELECT id, name FROM locations WHERE parent_id = :id ORDER BY id');
            $kids->execute([':id' => $id]);
            $up = $this->db->prepare('UPDATE locations SET parent_id = :p, name = :n WHERE id = :id');
            $kidRows = $kids->fetchAll();
            foreach ($kidRows as $k) {
                $up->execute([':p' => $l['parent_id'], ':n' => $this->freeName($l['owner_user_id'], $l['parent_id'], $k['name'], (int)$k['id']), ':id' => $k['id']]);
            }
            $st = $this->db->prepare('UPDATE items SET location_id = NULL WHERE location_id = :id');
            $st->execute([':id' => $id]);
            $unassigned = $st->rowCount();
            $this->db->prepare('UPDATE capture_sessions SET location_id = NULL WHERE location_id = :id')->execute([':id' => $id]);
            $this->db->prepare('DELETE FROM locations WHERE id = :id')->execute([':id' => $id]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->forget();
        return ['moved_up' => count($kidRows), 'unassigned' => $unassigned];
    }

    // ------------------------------------------------------------ sharing

    /**
     * Share a place (and everything inside it) with an email address. Owner only.
     * @throws LocationError
     */
    public function share(int $id, string $email): int
    {
        $l = $this->requireOwner($id);
        $owner = $this->user($l['owner_user_id']);
        if (strcasecmp($owner['email'], $email) === 0) {
            throw new LocationError('That\'s you: it\'s already yours.', 409);
        }
        if ($this->memberCount($id) >= self::MAX_MEMBERS) {
            throw new LocationError('A place can be shared with at most ' . self::MAX_MEMBERS . ' people.', 409);
        }
        $uid = $this->db->prepare('SELECT id FROM users WHERE email = :e');
        $uid->execute([':e' => $email]);
        $u = $uid->fetchColumn();
        $st = $this->db->prepare('INSERT INTO location_members (location_id, email, user_id) VALUES (:l, :e, :u) ON CONFLICT(location_id, email) DO NOTHING');
        $st->execute([':l' => $id, ':e' => $email, ':u' => $u === false ? null : (int)$u]);
        if ($st->rowCount() === 0) {
            throw new LocationError($email . ' already has access.', 409);
        }
        return (int)$this->db->lastInsertId();
    }

    private function memberRow(int $memberId): ?array
    {
        $st = $this->db->prepare('SELECT * FROM location_members WHERE id = :id');
        $st->execute([':id' => $memberId]);
        $r = $st->fetch();
        return $r ?: null;
    }

    /**
     * What taking someone's access away would do: whether they lose the place, and how many
     * of their things there (in collections they own) would move to a copy of the places
     * they're in, in their own locations.
     * @throws LocationError
     */
    public function removalPreview(int $id, int $memberId): array
    {
        $m = $this->checkRemoval($id, $memberId);
        return $this->removeAccess($m, true);
    }

    /** @throws LocationError */
    public function removeMember(int $id, int $memberId): array
    {
        $m = $this->checkRemoval($id, $memberId);
        return $this->removeAccess($m, false);
    }

    /** The owner removes anyone it's shared with directly; anyone removes themselves (leaves). */
    private function checkRemoval(int $id, int $memberId): array
    {
        $l = $this->get($id);
        $m = $this->memberRow($memberId);
        if ($l === null || $m === null || (int)$m['location_id'] !== $id) {
            throw new LocationError('That person doesn\'t have this place shared with them directly.', 404);
        }
        $self = $m['user_id'] !== null && (int)$m['user_id'] === $this->uid;
        if (!$self && $l['owner_user_id'] !== $this->uid) {
            throw new LocationError('Only its owner can stop sharing it.', 403);
        }
        return $m;
    }

    /**
     * Take one direct share away. If that means the person can no longer see some places,
     * their things there (in collections they own) move to a copy of those places, made at
     * the top of their own locations, so nothing of theirs is left in a place they can't see.
     */
    private function removeAccess(array $m, bool $dryRun): array
    {
        $id = (int)$m['location_id'];
        $target = $m['user_id'] !== null ? (int)$m['user_id'] : null;
        $result = ['loses_access' => $target !== null, 'items' => 0, 'by_collection' => [], 'places' => [], 'copy_name' => null];
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM location_members WHERE id = :id')->execute([':id' => (int)$m['id']]);
            if ($target !== null) {
                $still = (new self($this->db, $target))->visible();
                $branch = $this->subtree($id);
                $lost = array_values(array_filter($branch, function ($x) use ($still) {
                    return !isset($still[$x]);
                }));
                $result['loses_access'] = in_array($id, $lost, true);
                if ($lost) {
                    $in = implode(',', $lost);
                    $items = $this->db->prepare(
                        "SELECT i.id, i.location_id, c.name AS collection FROM items i
                           JOIN collections c ON c.id = i.collection_id
                           JOIN collection_members cm ON cm.collection_id = i.collection_id AND cm.role = 'owner' AND cm.user_id = :t
                          WHERE i.location_id IN ($in)"
                    );
                    $items->execute([':t' => $target]);
                    $theirs = $items->fetchAll();
                    $result['items'] = count($theirs);
                    $perPlace = [];
                    foreach ($theirs as $r) {
                        $result['by_collection'][$r['collection']] = ($result['by_collection'][$r['collection']] ?? 0) + 1;
                        $perPlace[(int)$r['location_id']] = ($perPlace[(int)$r['location_id']] ?? 0) + 1;
                    }
                    foreach ($perPlace as $pl => $n) {
                        $result['places'][] = ['path' => implode(' › ', array_reverse(array_column($this->chainWithin($pl, $lost), 'name'))), 'items' => $n];
                    }
                    if ($theirs) {
                        $map = $this->copyPlaces($lost, $target, $dryRun, $result['copy_name']);
                        if (!$dryRun) {
                            $mv = $this->db->prepare('UPDATE items SET location_id = :n WHERE id = :id');
                            foreach ($theirs as $r) {
                                $mv->execute([':n' => $map[(int)$r['location_id']], ':id' => $r['id']]);
                            }
                        }
                    }
                    if (!$dryRun) {
                        $this->db->prepare("UPDATE location_suggestions SET status = 'withdrawn', decided_at = :now
                                             WHERE user_id = :t AND status = 'open' AND location_id IN ($in)")
                            ->execute([':t' => $target, ':now' => $this->now()]);
                    }
                }
            }
            if ($dryRun) {
                $this->db->rollBack();
            } else {
                $this->db->commit();
            }
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->forget();
        return $result;
    }

    /** The chain from a place up, stopping at the first place not in $set. */
    private function chainWithin(int $id, array $set): array
    {
        $out = [];
        foreach ($this->chain($id) as $a) {
            if (!in_array($a['id'], $set, true)) {
                break;
            }
            $out[] = $a;
        }
        return $out;
    }

    /**
     * Copy the places in $ids (keeping how they nest) into $owner's own locations. Places
     * whose parent isn't being copied go at the top, renamed if the name is taken there.
     * @return array<int,int> old id => new id
     */
    private function copyPlaces(array $ids, int $owner, bool $dryRun, ?string &$firstName): array
    {
        $rows = [];
        foreach ($ids as $x) {
            $st = $this->db->prepare('SELECT id, parent_id, name, note FROM locations WHERE id = :id');
            $st->execute([':id' => $x]);
            $rows[$x] = $st->fetch();
        }
        $map = [];
        $depthOf = function ($x) use (&$depthOf, $rows) {
            $p = $rows[$x]['parent_id'];
            return ($p !== null && isset($rows[(int)$p])) ? 1 + $depthOf((int)$p) : 0;
        };
        uksort($rows, function ($a, $b) use ($depthOf) {
            return [$depthOf($a), $a] <=> [$depthOf($b), $b];
        });
        $ins = $this->db->prepare('INSERT INTO locations (owner_user_id, parent_id, name, note) VALUES (:o, :p, :n, :note)');
        foreach ($rows as $x => $r) {
            $p = $r['parent_id'] !== null && isset($map[(int)$r['parent_id']]) ? $map[(int)$r['parent_id']] : null;
            $name = $p === null ? $this->freeName($owner, null, $r['name']) : $r['name'];
            if ($firstName === null && $p === null) {
                $firstName = $name;
            }
            if ($dryRun) {
                $map[$x] = -$x;
                continue;
            }
            $ins->execute([':o' => $owner, ':p' => $p, ':n' => $name, ':note' => $r['note']]);
            $map[$x] = (int)$this->db->lastInsertId();
        }
        return $map;
    }

    /** The direct share this person has on a place, for leaving it. */
    public function ownMembership(int $id): ?int
    {
        $st = $this->db->prepare('SELECT id FROM location_members WHERE location_id = :l AND user_id = :u');
        $st->execute([':l' => $id, ':u' => $this->uid]);
        $v = $st->fetchColumn();
        return $v === false ? null : (int)$v;
    }

    // ------------------------------------------------------------ suggestions

    /**
     * A member suggests renaming, moving or deleting a place. A newer suggestion of the same
     * kind from the same person replaces their open one.
     * @throws LocationError
     */
    public function suggest(int $id, string $action, ?string $newName, ?int $newParent): int
    {
        $l = $this->get($id);
        if ($l === null) {
            throw new LocationError('That place doesn\'t exist, or isn\'t shared with you.', 404);
        }
        if ($l['owner_user_id'] === $this->uid) {
            throw new LocationError('It\'s yours, so you can change it yourself.', 400);
        }
        if (!in_array($action, ['rename', 'move', 'delete'], true)) {
            throw new LocationError('Unknown suggestion.', 400);
        }
        if ($action === 'rename' && ($newName === null || $newName === '' || strcasecmp($newName, $l['name']) === 0)) {
            throw new LocationError('Suggest a new name.', 400);
        }
        if ($action === 'move') {
            if ($newParent !== null) {
                $p = $this->get($newParent);
                if ($p === null || $p['owner_user_id'] !== $l['owner_user_id'] || in_array($newParent, $this->subtree($id), true)) {
                    throw new LocationError('Pick another of ' . $this->user($l['owner_user_id'])['email'] . '\'s places.', 400);
                }
            }
            if ($newParent === $l['parent_id']) {
                throw new LocationError('It\'s already there.', 400);
            }
        }
        $this->db->prepare("UPDATE location_suggestions SET status = 'withdrawn', decided_at = :now
                             WHERE location_id = :l AND user_id = :u AND action = :a AND status = 'open'")
            ->execute([':l' => $id, ':u' => $this->uid, ':a' => $action, ':now' => $this->now()]);
        $st = $this->db->prepare('INSERT INTO location_suggestions (location_id, user_id, action, new_name, new_parent_id) VALUES (:l, :u, :a, :n, :p)');
        $st->execute([':l' => $id, ':u' => $this->uid, ':a' => $action, ':n' => $action === 'rename' ? $newName : null,
                      ':p' => $action === 'move' ? $newParent : null]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * Suggestions for a place: the open ones, and this person's own decided in the last
     * fortnight (so they see that one was dismissed).
     */
    public function suggestions(int $id): array
    {
        if (!$this->canSee($id)) {
            return [];
        }
        $st = $this->db->prepare(
            "SELECT s.*, u.name AS author_name, u.email AS author_email, p.name AS new_parent_name
               FROM location_suggestions s JOIN users u ON u.id = s.user_id
               LEFT JOIN locations p ON p.id = s.new_parent_id
              WHERE s.location_id = :l AND (s.status = 'open' OR (s.user_id = :u AND s.status IN ('approved','dismissed') AND s.decided_at > :since))
              ORDER BY s.created_at, s.id"
        );
        $st->execute([':l' => $id, ':u' => $this->uid, ':since' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 14 * 86400)]);
        return array_map(function ($r) {
            return ['id' => (int)$r['id'], 'action' => $r['action'], 'new_name' => $r['new_name'],
                    'new_parent_id' => $r['new_parent_id'] !== null ? (int)$r['new_parent_id'] : null, 'new_parent_name' => $r['new_parent_name'],
                    'status' => $r['status'], 'mine' => (int)$r['user_id'] === $this->uid,
                    'author' => ['id' => (int)$r['user_id'], 'name' => $r['author_name'], 'email' => $r['author_email']],
                    'created_at' => $r['created_at'], 'decided_at' => $r['decided_at']];
        }, $st->fetchAll());
    }

    private function suggestion(int $sid): ?array
    {
        $st = $this->db->prepare('SELECT * FROM location_suggestions WHERE id = :id');
        $st->execute([':id' => $sid]);
        $r = $st->fetch();
        return $r ?: null;
    }

    /**
     * The owner approves (the change is made) or dismisses a suggestion.
     * @throws LocationError
     */
    public function decide(int $sid, bool $approve): array
    {
        $s = $this->suggestion($sid);
        if ($s === null || $s['status'] !== 'open') {
            throw new LocationError('That suggestion was already decided or withdrawn.', 404);
        }
        $id = (int)$s['location_id'];
        $l = $this->requireOwner($id);
        $result = [];
        if ($approve) {
            if ($s['action'] === 'rename') {
                $this->update($id, (string)$s['new_name'], $l['note']);
            } elseif ($s['action'] === 'move') {
                $this->move($id, $s['new_parent_id'] !== null ? (int)$s['new_parent_id'] : null);
            } else {
                $result = $this->delete($id);
            }
        }
        if (!($approve && $s['action'] === 'delete')) { // a deleted place takes its suggestions with it
            $this->db->prepare('UPDATE location_suggestions SET status = :s, decided_at = :now WHERE id = :id')
                ->execute([':s' => $approve ? 'approved' : 'dismissed', ':now' => $this->now(), ':id' => $sid]);
        }
        return $result;
    }

    /** @throws LocationError */
    public function withdraw(int $sid): void
    {
        $s = $this->suggestion($sid);
        if ($s === null || $s['status'] !== 'open' || (int)$s['user_id'] !== $this->uid) {
            throw new LocationError('That suggestion isn\'t yours to withdraw, or it was already decided.', 404);
        }
        $this->db->prepare("UPDATE location_suggestions SET status = 'withdrawn', decided_at = :now WHERE id = :id")
            ->execute([':now' => $this->now(), ':id' => $sid]);
    }

    // ------------------------------------------------------------ what's in a place

    const SORTS = [
        'recent' => 'i.added_at DESC, i.id DESC',
        'name' => 'i.title COLLATE NOCASE, i.id',
        'year' => 'i.year IS NULL, i.year DESC, i.title COLLATE NOCASE',
        'year_old' => 'i.year IS NULL, i.year ASC, i.title COLLATE NOCASE',
        'owner' => 'owner_name COLLATE NOCASE, i.title COLLATE NOCASE',
    ];

    /**
     * Everything in a place (or in it and the places inside it), from every collection and
     * owner, with each thing's collection, owner, and whether this person can change it.
     * @param string $scope 'all' (the place and everything inside it), 'here', or a place id inside it
     * @param array<string,string> $filters kind-field filters, used only with a single kind
     */
    public function items(int $id, string $scope, string $kind, string $owner, array $filters, string $q, string $sort, int $offset): array
    {
        $tree = $this->subtree($id);
        if ($scope === 'here') {
            $ids = [$id];
        } elseif (ctype_digit($scope) && in_array((int)$scope, $tree, true)) {
            $ids = $this->subtree((int)$scope);
        } else {
            $ids = $tree;
        }
        $in = implode(',', array_map('intval', $ids));
        $where = ["i.location_id IN ($in)"];
        $p = [':u' => $this->uid];
        if ($kind !== '') {
            $where[] = 'i.kind = :kind';
            $p[':kind'] = $kind;
            $j = 0;
            foreach (Kinds::fields($kind, 'filter') as $key => $f) {
                $v = $filters[$key] ?? '';
                if (is_string($v) && $v !== '' && preg_match(Kinds::FIELD_KEY, $key)) {
                    $where[] = "json_extract(i.details, '$." . $key . "') = :f$j";
                    $p[":f$j"] = $v;
                    $j++;
                }
            }
        }
        if ($owner !== '' && ctype_digit($owner)) {
            $where[] = 'co.user_id = :owner';
            $p[':owner'] = (int)$owner;
        }
        if ($q !== '') {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
            $where[] = "(i.title LIKE :q1 ESCAPE '!' OR i.creator LIKE :q2 ESCAPE '!' OR i.identifier LIKE :q3 ESCAPE '!' OR i.notes LIKE :q4 ESCAPE '!')";
            $p[':q1'] = $p[':q2'] = $p[':q3'] = $p[':q4'] = $like;
        }
        $from = "FROM items i
                 JOIN collections c ON c.id = i.collection_id
                 LEFT JOIN collection_members co ON co.collection_id = i.collection_id AND co.role = 'owner'
                 LEFT JOIN users ou ON ou.id = co.user_id
                 LEFT JOIN locations l ON l.id = i.location_id";
        $w = 'WHERE ' . implode(' AND ', $where);
        $order = self::SORTS[$sort] ?? null;
        if ($order === null && $kind !== '' && preg_match(Kinds::FIELD_KEY, $sort) && isset(Kinds::fields($kind, 'sort')[$sort])) {
            $x = "json_extract(i.details, '$." . $sort . "')";
            $order = "$x IS NULL, $x COLLATE NOCASE, i.title COLLATE NOCASE";
        }
        $order = $order ?? self::SORTS['recent'];

        $cnt = $this->db->prepare("SELECT COUNT(*) $from $w");
        $cnt->execute(array_diff_key($p, [':u' => 1]));
        $total = (int)$cnt->fetchColumn();
        $st = $this->db->prepare(
            "SELECT i.*, l.name AS location, c.name AS collection_name, c.kind AS collection_kind,
                    co.user_id AS owner_id, COALESCE(NULLIF(ou.name, ''), ou.email) AS owner_name,
                    EXISTS (SELECT 1 FROM collection_members me WHERE me.collection_id = i.collection_id AND me.user_id = :u) AS can_edit
             $from $w ORDER BY $order LIMIT :limit OFFSET :offset"
        );
        foreach ($p as $k => $v) {
            $st->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $st->bindValue(':limit', TC_PAGE_SIZE, PDO::PARAM_INT);
        $st->bindValue(':offset', $offset, PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll();

        // What the filters can offer: kinds and owners here, and the chosen kind's field values.
        $facet = function (string $sql) use ($in) {
            return $this->db->query($sql)->fetchAll();
        };
        $kinds = array_map(function ($r) {
            return ['kind' => $r['kind'], 'name' => Kinds::get($r['kind'])['name'], 'item_count' => (int)$r['n']];
        }, $facet("SELECT i.kind, COUNT(*) AS n FROM items i WHERE i.location_id IN ($in) GROUP BY i.kind ORDER BY i.kind"));
        $owners = array_map(function ($r) {
            return ['id' => $r['user_id'] !== null ? (int)$r['user_id'] : null, 'name' => $r['name'], 'item_count' => (int)$r['n']];
        }, $facet("SELECT co.user_id, COALESCE(NULLIF(ou.name, ''), ou.email) AS name, COUNT(*) AS n
                     FROM items i LEFT JOIN collection_members co ON co.collection_id = i.collection_id AND co.role = 'owner'
                     LEFT JOIN users ou ON ou.id = co.user_id
                    WHERE i.location_id IN ($in) GROUP BY co.user_id ORDER BY name"));
        $fieldValues = [];
        if ($kind !== '') {
            foreach (Kinds::fields($kind, 'filter') as $key => $f) {
                $x = "json_extract(i.details, '$." . $key . "')";
                $s = $this->db->prepare("SELECT $x AS value, COUNT(*) AS n FROM items i WHERE i.location_id IN ($in) AND i.kind = :k AND COALESCE($x, '') <> '' GROUP BY 1 ORDER BY 1 COLLATE NOCASE");
                $s->execute([':k' => $kind]);
                $fieldValues[$key] = array_map(function ($r) {
                    return ['value' => (string)$r['value'], 'item_count' => (int)$r['n']];
                }, $s->fetchAll());
            }
        }
        return ['items' => $rows, 'total' => $total, 'offset' => $offset, 'has_more' => $offset + count($rows) < $total,
                'kinds' => $kinds, 'owners' => $owners, 'filters' => $fieldValues];
    }
}

/** A refused location change, with the HTTP status to answer with. */
final class LocationError extends RuntimeException
{
}
