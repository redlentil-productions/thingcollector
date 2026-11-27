<?php
/** Sign-in, sign-out, switching collections, and sharing a collection. */
require __DIR__ . '/bootstrap.php';

$action = $_GET['action'] ?? '';

try {
    $db = Database::connection();
    $acc = new Accounts($db);

    $requireOwner = function (array $ctx) {
        if ($ctx['role'] !== 'owner') {
            brickscan_fail('Only the collection\'s owner can do that.', 403);
        }
    };

    switch ($action) {
        case 'google':
            // The page hands us the ID token from "Sign in with Google".
            brickscan_require_method('POST');
            $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
            if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
                brickscan_fail('Sign-in must come from this site.', 403);
            }
            $in = brickscan_body();
            $jwt = is_string($in['credential'] ?? null) ? $in['credential'] : '';
            if ($jwt === '' || strlen($jwt) > 8192) {
                brickscan_fail('No sign-in token was sent.', 400);
            }
            try {
                $claims = (new GoogleIdToken($db))->verify($jwt);
            } catch (AuthException $e) {
                brickscan_fail($e->getMessage(), 401, $e);
            }
            $email = (string)$claims['email'];
            $allowlisted = Accounts::isAllowlisted($email);
            if (!$allowlisted && !$acc->hasInvite($email)) {
                brickscan_fail($email . ' isn\'t on the list for this app. Ask the owner to share a collection with this address.', 403);
            }

            $db->beginTransaction();
            try {
                $user = $acc->upsertUser($claims);
                $acc->claimInvites((int)$user['id'], $email);
                if ($allowlisted) {
                    $acc->ensureOwnCollection($user);
                }
                $m = $acc->memberships((int)$user['id']);
                $db->commit();
            } catch (Throwable $e) {
                $db->rollBack();
                throw $e;
            }
            if (!$m) {
                brickscan_fail('You don\'t have access to a collection yet.', 403);
            }
            $s = $acc->createSession((int)$user['id'], $m[0]['id']);
            Accounts::setCookie($s['token'], time() + BRICKSCAN_SESSION_DAYS * 86400);
            brickscan_respond(['ok' => true]);

        case 'logout':
            brickscan_require_method('POST');
            $ctx = brickscan_require_auth(false);
            $acc->deleteSession($ctx['token_hash']);
            Accounts::setCookie('', 1);
            brickscan_respond(['ok' => true]);

        case 'me':
            $ctx = brickscan_require_auth(false);
            brickscan_respond(['ok' => true] + brickscan_me($ctx, $acc));

        case 'switch':
            brickscan_require_method('POST');
            $ctx = brickscan_require_auth(false);
            $in = brickscan_body();
            $cid = brickscan_id($in['collection_id'] ?? null);
            if ($cid === null || $acc->role($ctx['user_id'], $cid) === null) {
                brickscan_fail('You aren\'t a member of that collection.', 404);
            }
            $acc->setSessionCollection($ctx['token_hash'], $cid);
            brickscan_respond(['ok' => true]);

        case 'members':
            $ctx = brickscan_require_auth();
            brickscan_respond(['ok' => true, 'members' => $acc->members($ctx['collection_id'])]);

        case 'add_member':
            brickscan_require_method('POST');
            $ctx = brickscan_require_auth();
            $requireOwner($ctx);
            $in = brickscan_body();
            $email = strtolower(brickscan_text($in['email'] ?? '', 254));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                brickscan_fail('Enter a full email address, like name@gmail.com.', 400);
            }
            try {
                $id = $acc->addMember($ctx['collection_id'], $email);
            } catch (RangeException $e) {
                brickscan_fail($e->getMessage(), 409);
            }
            if ($id === null) {
                brickscan_fail($email . ' already has access.', 409);
            }
            brickscan_respond(['ok' => true, 'members' => $acc->members($ctx['collection_id'])]);

        case 'remove_member':
            // Owners can remove anyone but themselves; members can remove themselves (leave).
            brickscan_require_method('POST');
            $ctx = brickscan_require_auth();
            $in = brickscan_body();
            $mid = brickscan_id($in['member_id'] ?? null);
            $m = $mid !== null ? $acc->member($ctx['collection_id'], $mid) : null;
            if (!$m) {
                brickscan_fail('That person isn\'t in this collection.', 404);
            }
            $self = $m['user_id'] !== null && (int)$m['user_id'] === $ctx['user_id'];
            if ($m['role'] === 'owner') {
                brickscan_fail('The owner can\'t be removed.', 400);
            }
            if (!$self) {
                $requireOwner($ctx);
            }
            $acc->removeMember($mid);
            brickscan_respond(['ok' => true, 'left' => $self]);

        case 'rename':
            brickscan_require_method('POST');
            $ctx = brickscan_require_auth();
            $requireOwner($ctx);
            $in = brickscan_body();
            $name = brickscan_text($in['name'] ?? '', 200);
            $len = brickscan_strlen($name);
            if ($len < 1 || $len > 60) {
                brickscan_fail('Collection names must be 1 to 60 characters.', 400);
            }
            $acc->renameCollection($ctx['collection_id'], $name);
            brickscan_respond(['ok' => true]);

        default:
            brickscan_fail('Unknown action.', 404);
    }
} catch (Throwable $e) {
    brickscan_fail('Something went wrong.', 500, $e);
}
