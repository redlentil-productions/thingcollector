<?php
/**
 * Locations: the tree, a place's details and what's in it, changing places, sharing them,
 * and suggestions. Every rule lives in src/Locations.php; this only reads requests.
 */
require __DIR__ . '/bootstrap.php';

$action = $_GET['action'] ?? '';

try {
    $ctx = tc_require_auth(false);
    $db = Database::connection();
    $loc = new Locations($db, (int)$ctx['user_id']);

    $name = function ($v) {
        $n = tc_text($v ?? '', 200);
        $len = tc_strlen($n);
        if ($len < 1 || $len > 60) {
            tc_fail('Location names must be 1 to 60 characters.', 400);
        }
        return $n;
    };
    $note = function ($v) {
        $n = tc_text($v ?? '', 120);
        return $n !== '' ? $n : null;
    };
    /** A place this person can see, or 404. */
    $place = function ($v) use ($loc) {
        $id = tc_id($v);
        if ($id === null || !$loc->canSee($id)) {
            tc_fail('That place doesn\'t exist, or isn\'t shared with you.', 404);
        }
        return $id;
    };
    /** null (top level) or a place id. */
    $parent = function ($v) {
        if ($v === null || $v === '' || $v === 0 || $v === '0') {
            return null;
        }
        $id = tc_id($v);
        if ($id === null) {
            tc_fail('Pick a place, or the top level.', 400);
        }
        return $id;
    };

    switch ($action) {
        case 'tree':
            tc_respond(['ok' => true, 'locations' => $loc->tree(), 'max_depth' => Locations::MAX_DEPTH]);

        case 'detail':
            $id = $place($_GET['id'] ?? null);
            $l = $loc->get($id);
            tc_respond(['ok' => true,
                'location' => ['id' => $id, 'name' => $l['name'], 'note' => $l['note'], 'parent_id' => $l['parent_id'],
                               'role' => $loc->role($id), 'own_member_id' => $loc->ownMembership($id)],
                'path' => $loc->path($id),
                'access' => $loc->access($id),
                'suggestions' => $loc->suggestions($id),
            ]);

        case 'items':
            $id = $place($_GET['id'] ?? null);
            $filters = [];
            foreach ((array)($_GET['f'] ?? []) as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $filters[$k] = tc_text($v, 120);
                }
            }
            $res = $loc->items($id, (string)($_GET['scope'] ?? 'all'), (string)($_GET['kind'] ?? ''), (string)($_GET['owner'] ?? ''),
                $filters, tc_text($_GET['q'] ?? '', 100), (string)($_GET['sort'] ?? 'recent'), max(0, (int)($_GET['offset'] ?? 0)));
            $res['items'] = array_map(function ($r) {
                return tc_catalog_out($r) + [
                    'collection_id' => (int)$r['collection_id'],
                    'collection_name' => Kinds::collectionName((string)$r['collection_kind'], (string)$r['collection_name']),
                    'owner_id' => $r['owner_id'] !== null ? (int)$r['owner_id'] : null,
                    'owner_name' => $r['owner_name'],
                    'can_edit' => (bool)$r['can_edit'],
                ];
            }, $res['items']);
            $res['filters'] = (object)$res['filters'];
            tc_respond(['ok' => true] + $res);

        case 'create':
            tc_require_method('POST');
            $in = tc_body();
            tc_respond(['ok' => true, 'id' => $loc->create($name($in['name'] ?? ''), $note($in['note'] ?? ''), $parent($in['parent_id'] ?? null))]);

        case 'update':
            tc_require_method('POST');
            $in = tc_body();
            $loc->update($place($in['id'] ?? null), $name($in['name'] ?? ''), $note($in['note'] ?? ''));
            tc_respond(['ok' => true]);

        case 'move':
            tc_require_method('POST');
            $in = tc_body();
            $loc->move($place($in['id'] ?? null), $parent($in['parent_id'] ?? null));
            tc_respond(['ok' => true]);

        case 'delete':
            tc_require_method('POST');
            $in = tc_body();
            tc_respond(['ok' => true] + $loc->delete($place($in['id'] ?? null)));

        case 'share':
            tc_require_method('POST');
            $in = tc_body();
            $id = $place($in['id'] ?? null);
            $email = strtolower(tc_text($in['email'] ?? '', 254));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                tc_fail('Enter a full email address, like name@gmail.com.', 400);
            }
            $loc->share($id, $email);
            tc_respond(['ok' => true, 'access' => $loc->access($id)]);

        case 'removal_preview':
            // What stopping sharing (or leaving) would do, for the confirmation.
            $id = $place($_GET['id'] ?? null);
            tc_respond(['ok' => true] + $loc->removalPreview($id, (int)($_GET['member_id'] ?? 0)));

        case 'remove_member':
            tc_require_method('POST');
            $in = tc_body();
            $id = $place($in['id'] ?? null);
            $res = $loc->removeMember($id, (int)($in['member_id'] ?? 0));
            tc_respond(['ok' => true] + $res);

        case 'suggest':
            tc_require_method('POST');
            $in = tc_body();
            $id = $place($in['id'] ?? null);
            $action2 = is_string($in['action'] ?? null) ? $in['action'] : '';
            $newName = $action2 === 'rename' ? $name($in['new_name'] ?? '') : null;
            $newParent = $action2 === 'move' ? $parent($in['new_parent_id'] ?? null) : null;
            $loc->suggest($id, $action2, $newName, $newParent);
            tc_respond(['ok' => true, 'suggestions' => $loc->suggestions($id)]);

        case 'decide':
            tc_require_method('POST');
            $in = tc_body();
            tc_respond(['ok' => true] + $loc->decide((int)($in['suggestion_id'] ?? 0), !empty($in['approve'])));

        case 'withdraw':
            tc_require_method('POST');
            $in = tc_body();
            $loc->withdraw((int)($in['suggestion_id'] ?? 0));
            tc_respond(['ok' => true]);

        default:
            tc_fail('Unknown action.', 404);
    }
} catch (LocationError $e) {
    tc_fail($e->getMessage(), $e->getCode() ?: 400);
} catch (Throwable $e) {
    tc_fail('Something went wrong.', 500, $e);
}
