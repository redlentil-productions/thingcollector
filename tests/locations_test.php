<?php
/**
 * Nested, shared locations: who sees what, the rules for changing places, sharing and
 * unsharing (with things moved to a copy), suggestions, and what's in a place.
 *
 *   php tests/locations_test.php
 *
 * Works on a database in memory; never touches the app's own.
 */

declare(strict_types=1);

define('TC_PAGE_SIZE', 60);
define('TC_KINDS', []);
$app = dirname(__DIR__);
foreach (['Kinds', 'LookupLimits', 'Accounts', 'Locations'] as $c) {
    require_once "$app/src/$c.php";
}

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    if (!$ok) {
        $failures++;
    }
}
/** The error a call throws, or '' if it doesn't. */
function refused(callable $f): string
{
    try {
        $f();
    } catch (LocationError $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
    return '';
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec(file_get_contents("$app/data/schema.sql"));
$db->exec('PRAGMA foreign_keys = ON');
$db->exec(<<<'SQL'
INSERT INTO users (id, google_sub, email, name) VALUES (1, 'g1', 'maya@example.com', 'Maya'), (2, 'g2', 'theo@example.com', 'Theo');
INSERT INTO collections (id, name, kind) VALUES (1, 'Books', 'books'), (2, 'Vinyl', 'vinyl'), (3, 'Comics', 'generic');
INSERT INTO collection_members (collection_id, email, user_id, role) VALUES
  (1, 'maya@example.com', 1, 'owner'), (1, 'theo@example.com', 2, 'member'),
  (2, 'theo@example.com', 2, 'owner'), (2, 'maya@example.com', 1, 'member'),
  (3, 'theo@example.com', 2, 'owner');
SQL);
$maya = new Locations($db, 1);
$theo = new Locations($db, 2);
$fresh = function (int $u) use ($db) { return new Locations($db, $u); };

echo "Building places\n";
$house = $maya->create('House', null, null);
$living = $maya->create('Living room', 'Ground floor', $house);
$bookcase = $maya->create('Bookcase', null, $living);
$records = $maya->create('Record shelf', null, $living);
$basement = $maya->create('Basement', null, $house);
$storage = $maya->create('Storage unit', null, null);
$office = $theo->create('Theo\'s office', null, null);
check(count($maya->visible()) === 6 && count($theo->visible()) === 1, 'each person sees only their own places');
check(str_starts_with(refused(fn() => $maya->create('BOOKCASE', null, $living)), '409'), 'a name can\'t repeat in the same place');
check(refused(fn() => $maya->create('Bookcase', null, $basement)) === '', 'but it can in another place');
$deep = $maya->create('Box', null, $bookcase); // House > Living room > Bookcase > Box: 4 levels
check(str_starts_with(refused(fn() => $maya->create('Tin', null, $deep)), '400'), 'places stop at 4 levels deep');
check(str_starts_with(refused(fn() => $theo->create('Shelf', null, $living)), '404'), 'nobody adds inside a place they can\'t see');

echo "Sharing\n";
$maya->share($house, 'theo@example.com');
$maya->share($living, 'ruth@example.com');
$theo = $fresh(2);
check($theo->role($bookcase) === 'member' && $theo->role($house) === 'member' && $theo->role($office) === 'owner',
    'sharing House shares everything inside it');
$tv = $theo->create('TV cabinet', null, $living);
check((int)$db->query("SELECT owner_user_id FROM locations WHERE id = $tv")->fetchColumn() === 1, 'a place a member adds belongs to the tree\'s owner');
check(str_starts_with(refused(fn() => $theo->update($living, 'Den', null)), '403')
    && str_starts_with(refused(fn() => $theo->move($living, null)), '403')
    && str_starts_with(refused(fn() => $theo->delete($living)), '403')
    && str_starts_with(refused(fn() => $theo->share($living, 'x@example.com')), '403'), 'only the owner renames, moves, deletes or shares');
$a = $maya->access($bookcase);
check($a['owner']['email'] === 'maya@example.com' && $a['direct'] === []
    && array_column($a['via'], 'email') === ['ruth@example.com', 'theo@example.com']
    && $a['via'][0]['pending'] === true && $a['via'][0]['via']['name'] === 'Living room' && $a['via'][1]['via']['name'] === 'House',
    'who has access: the owner, and people who have it through a place it\'s in, with pending invites marked');
$t = array_column($theo->tree(), null, 'id');
check($t[$house]['parent_id'] === null && $t[$living]['parent_id'] === $house && $t[$house]['role'] === 'member'
    && $t[$house]['owner']['email'] === 'maya@example.com' && $t[$office]['shared'] === false && $t[$bookcase]['shared'] === true,
    'Theo\'s tree has House at the top, marked as Maya\'s and shared');
$mt = array_column($fresh(1)->tree(), null, 'id');
check($mt[$storage]['shared'] === false && $mt[$house]['shared'] === true, 'Maya\'s tree marks which places are shared');
check(str_starts_with(refused(fn() => $maya->share($house, 'THEO@example.com')), '409'), 'sharing twice with the same person is refused');

echo "Moving\n";
$maya = $fresh(1);
check(str_starts_with(refused(fn() => $maya->move($living, $bookcase)), '400'), 'a place can\'t move inside itself');
check(str_starts_with(refused(fn() => $maya->move($living, $basement)), '400'), 'or deeper than 4 levels');
check(str_starts_with(refused(fn() => $maya->move($house, $office)), '400'), 'or into someone else\'s place');
$maya->move($records, $basement);
check($fresh(1)->get($records)['parent_id'] === $basement, 'Record shelf moves into Basement');
$maya = $fresh(1);
$maya->move($records, $living);

echo "Suggestions\n";
$theo = $fresh(2);
$sid = $theo->suggest($living, 'rename', 'Family room', null);
check(str_starts_with(refused(fn() => $maya->suggest($living, 'rename', 'X', null)), '400'), 'the owner doesn\'t suggest, they just change it');
$s = $fresh(1)->suggestions($living);
check(count($s) === 1 && $s[0]['action'] === 'rename' && $s[0]['new_name'] === 'Family room' && $s[0]['author']['name'] === 'Theo',
    'the owner sees Theo\'s suggestion');
check(array_column($fresh(1)->tree(), 'suggestions', 'id')[$living] === 1, 'and its count in the tree');
check(str_starts_with(refused(fn() => $fresh(1)->withdraw($sid)), '404'), 'only its author withdraws it');
$fresh(1)->decide($sid, true);
check($fresh(1)->get($living)['name'] === 'Family room', 'approving it renames the place');
$sid2 = $fresh(2)->suggest($living, 'move', null, $basement);
$fresh(1)->decide($sid2, false);
$mine = $fresh(2)->suggestions($living);
check($fresh(1)->get($living)['parent_id'] === $house && count($mine) === 2 && $mine[1]['status'] === 'dismissed',
    'dismissing changes nothing, and Theo sees it was dismissed');
$sid3 = $fresh(2)->suggest($living, 'delete', null, null);
$fresh(2)->withdraw($sid3);
check($fresh(1)->suggestions($living) === [], 'a withdrawn suggestion disappears');
$db->exec("UPDATE locations SET name = 'Living room' WHERE id = $living");

echo "What's in a place\n";
$db->exec("INSERT INTO items (id, collection_id, kind, title, year, location_id, details) VALUES
  (1, 1, 'books', 'Piranesi', 2020, $bookcase, '{\"publisher\":\"Bloomsbury\"}'),
  (2, 2, 'vinyl', 'Rumours', 1977, $records, '{}'),
  (3, 3, 'generic', 'Saga', 2012, $bookcase, '{}'),
  (4, 1, 'books', 'The Overstory', 2018, $living, '{\"publisher\":\"Norton\"}'),
  (5, 1, 'books', 'Middlemarch', 1871, $storage, '{}')");
$r = $fresh(1)->items($living, 'all', '', '', [], '', 'year_old', 0);
check($r['total'] === 4 && array_column($r['items'], 'title') === ['Rumours', 'Saga', 'The Overstory', 'Piranesi'],
    'everything in Living room and the places inside it, from every owner, oldest first');
$edit = array_column($r['items'], 'can_edit', 'title');
check((int)$edit['Piranesi'] === 1 && (int)$edit['Rumours'] === 1 && (int)$edit['Saga'] === 0,
    'Maya can change things in her collections and Vinyl (shared with her), not Theo\'s Comics');
$owners = array_column($r['owners'], 'item_count', 'name');
check($owners === ['Maya' => 2, 'Theo' => 2] && array_column($r['kinds'], 'item_count', 'kind') === ['books' => 2, 'generic' => 1, 'vinyl' => 1],
    'the filters offer each kind and owner with counts');
check(array_column($fresh(1)->items($living, 'here', '', '', [], '', 'name', 0)['items'], 'title') === ['The Overstory'], 'just what\'s directly in it');
$r = $fresh(1)->items($living, 'all', 'books', '', ['publisher' => 'Bloomsbury'], '', 'name', 0);
check(array_column($r['items'], 'title') === ['Piranesi'] && count($r['filters']['publisher']) === 2, 'a kind\'s own filter, once a kind is picked');
check(array_column($fresh(1)->items($living, 'all', '', '2', [], 'ru', 'name', 0)['items'], 'title') === ['Rumours'], 'owner filter and search');

echo "Unsharing and leaving\n";
$p = $fresh(1)->removalPreview($house, $fresh(1)->access($house)['direct'][0]['member_id']);
check($p['loses_access'] && $p['items'] === 2 && $p['by_collection'] === ['Vinyl' => 1, 'Comics' => 1]
    && $fresh(2)->canSee($house), 'the preview counts Theo\'s things in House, and changes nothing');
$maya->share($living, 'theo@example.com'); // Theo also has Living room directly
$res = $fresh(1)->removeMember($house, $fresh(1)->access($house)['direct'][0]['member_id']);
$theo = $fresh(2);
check(!$theo->canSee($house) && $theo->canSee($living) && $theo->canSee($bookcase) && $res['items'] === 0,
    'with Living room shared directly too, Theo keeps it, and nothing of his moves');
$res = $fresh(1)->removeMember($living, (int)$db->query("SELECT id FROM location_members WHERE location_id = $living AND email = 'theo@example.com'")->fetchColumn());
$theo = $fresh(2);
$copyRoot = (int)$db->query("SELECT id FROM locations WHERE owner_user_id = 2 AND parent_id IS NULL AND name = 'Living room'")->fetchColumn();
$where = fn($i) => (int)$db->query("SELECT location_id FROM items WHERE id = $i")->fetchColumn();
check(!$theo->canSee($living) && $res['items'] === 2 && $copyRoot > 0, 'losing Living room, Theo gets a copy of it in his own places');
check($theo->get($where(2))['name'] === 'Record shelf' && $theo->get($where(2))['parent_id'] === $copyRoot
    && $theo->get($where(3))['name'] === 'Bookcase' && $where(1) === $bookcase,
    'his record and comic move into the copies; Maya\'s book stays put');
$ruth = (int)$db->query("SELECT id FROM location_members WHERE email = 'ruth@example.com'")->fetchColumn();
check($fresh(1)->removeMember($living, $ruth)['items'] === 0, 'an invite nobody accepted just goes');
$fresh(1)->share($storage, 'theo@example.com');
$leave = $fresh(2)->ownMembership($storage);
check($leave !== null && $fresh(2)->removeMember($storage, $leave)['loses_access'] && !$fresh(2)->canSee($storage), 'Theo can leave a place himself');
check(str_starts_with(refused(fn() => $fresh(2)->removeMember($living, 999)), '404'), 'but can\'t remove anyone from Maya\'s places');

echo "Deleting\n";
$maya = $fresh(1);
$maya->create('Bookcase', null, $house); // the same name one level up
$res = $maya->delete($living);
$kids = $db->query("SELECT name FROM locations WHERE parent_id = $house ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
check($res['moved_up'] === 3 && $kids === ['Basement', 'Bookcase', 'Bookcase (2)', 'Record shelf', 'TV cabinet'],
    'the places inside move up a level, renamed if the name is taken there');
check($where(4) === 0 && $where(1) === $bookcase && $res['unassigned'] === 1, 'things directly in it lose their location; the rest stay');
check($db->query('PRAGMA foreign_key_check')->fetchAll() === [], 'no broken references');

echo "Accounts\n";
$acc = new Accounts($db);
$fresh(1)->share($house, 'newperson@example.com');
check($acc->hasInvite('newperson@example.com'), 'someone a place is shared with may sign in');
$db->exec("INSERT INTO users (id, google_sub, email, name) VALUES (3, 'g3', 'newperson@example.com', 'New')");
$acc->claimInvites(3, 'newperson@example.com');
check($fresh(3)->canSee($house) && $acc->hasSharedLocation(3), 'and sees it once they do');
$acc->deleteAccount(1, 'maya@example.com');
check((int)$db->query('SELECT COUNT(*) FROM locations WHERE owner_user_id = 1')->fetchColumn() === 0
    && $db->query('PRAGMA foreign_key_check')->fetchAll() === [] && !$fresh(3)->canSee($house),
    'deleting Maya\'s account removes her places, nested or not');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
