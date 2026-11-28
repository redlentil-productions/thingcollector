<?php
/** Sign-in, sign-out, switching collections, and sharing a collection. */
require __DIR__ . '/bootstrap.php';

$action = $_GET['action'] ?? '';

try {
    $db = Database::connection();
    $acc = new Accounts($db);

    // Sign-in requests must come from this site's own pages.
    $sameSite = function () {
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
            tc_fail('Sign-in must come from this site.', 403);
        }
    };

    /**
     * Finishes any sign-in: finds or makes the account ($findUser), attaches invitations to
     * it, hands the pre-accounts inventory to the admin, and signs this browser in.
     * $mayStart: may have no collection yet (and start one), rather than only invited ones.
     */
    $signIn = function (callable $findUser, string $email, bool $mayStart) use ($db, $acc) {
        $db->beginTransaction();
        try {
            $user = $findUser();
            $acc->claimInvites((int)$user['id'], $email);
            if (Accounts::isListed($email)) {
                $acc->claimLegacyInventory($user);
            }
            $m = $acc->memberships((int)$user['id']);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        if (!$m && !$mayStart) {
            tc_fail('You don\'t have access to a collection yet.', 403);
        }
        // No collection yet: the page opens on Your collections, ready to start one.
        $s = $acc->createSession((int)$user['id'], $m ? $m[0]['id'] : null);
        Accounts::setCookie($s['token'], time() + TC_SESSION_DAYS * 86400);
        tc_respond(['ok' => true]);
    };

    $requireOwner = function (array $ctx) {
        if ($ctx['role'] !== 'owner') {
            tc_fail('Only the collection\'s owner can do that.', 403);
        }
    };

    switch ($action) {
        case 'google':
            // The page hands us the ID token from "Sign in with Google".
            tc_require_method('POST');
            $sameSite();
            $in = tc_body();
            $jwt = is_string($in['credential'] ?? null) ? $in['credential'] : '';
            if ($jwt === '' || strlen($jwt) > 8192) {
                tc_fail('No sign-in token was sent.', 400);
            }
            try {
                $claims = (new GoogleIdToken($db))->verify($jwt);
            } catch (AuthException $e) {
                tc_fail($e->getMessage(), 401, $e);
            }
            $email = (string)$claims['email'];
            if (!Accounts::mayUseGoogle($email) && !$acc->hasInvite($email)) {
                tc_fail($email . ' isn\'t on the list for this app. Ask the owner to share a collection with this address.', 403);
            }
            $signIn(function () use ($acc, $claims) {
                return $acc->upsertUser($claims);
            }, $email, Accounts::mayUseGoogle($email));

        case 'email_link':
            // Emails a sign-in link. The answer is the same whether or not the address may
            // sign in, so the form can't be used to find out who uses the app.
            tc_require_method('POST');
            $sameSite();
            if (!EmailLinks::enabled()) {
                tc_fail('Email sign-in isn\'t turned on here.', 404);
            }
            $problem = EmailLinks::configProblem();
            if ($problem !== null) {
                tc_fail('Email sign-in isn\'t set up yet.', 500, new RuntimeException($problem));
            }
            $in = tc_body();
            $email = strtolower(tc_text($in['email'] ?? '', 254));
            if (!Mailer::isAddress($email)) {
                tc_fail('Enter a full email address, like name@example.com.', 400);
            }
            $sent = ['ok' => true, 'message' => 'If ' . $email . ' can sign in here, a link is on its way. It works for '
                . (int)TC_EMAIL_LINK_MINUTES . ' minutes.'];
            $links = new EmailLinks($db);
            $allowed = $acc->mayGetEmailLink($email);
            $why = $links->spend($email, (string)($_SERVER['REMOTE_ADDR'] ?? ''), time(), $allowed);
            if ($why !== null) {
                tc_fail($why, 429);
            }
            if (!$allowed) {
                tc_respond($sent);
            }
            $site = EmailLinks::siteUrl();
            $link = $site . '?signin=' . $links->create($email, time());
            $view = is_string($in['view'] ?? null) ? $in['view'] : '';
            if ($view !== 'generic' && isset(Kinds::enabled()[$view])) { // back to /vinyl or the like after signing in
                $link .= '&view=' . rawurlencode($view);
            }
            [$subject, $body] = EmailLinks::message($link, (string)parse_url($site, PHP_URL_HOST));
            try {
                Mailer::send($email, $subject, $body);
            } catch (MailException $e) {
                tc_fail('The sign-in email couldn\'t be sent. Try again in a minute, or sign in with Google.', 502, $e);
            }
            tc_respond($sent);

        case 'email_signin':
            // The "Sign in" button on the page an emailed link opens.
            tc_require_method('POST');
            $sameSite();
            if (!EmailLinks::enabled()) {
                tc_fail('Email sign-in isn\'t turned on here.', 404);
            }
            $in = tc_body();
            $token = is_string($in['token'] ?? null) ? $in['token'] : '';
            $email = (new EmailLinks($db))->consume($token, time());
            if ($email === null) {
                tc_fail('That sign-in link has expired or was already used. Ask for a new one.', 401);
            }
            // Checked again: sharing may have been taken away since the link was sent.
            if (!$acc->mayGetEmailLink($email)) {
                tc_fail($email . ' isn\'t on the list for this app. Ask the owner to share a collection with this address.', 403);
            }
            $signIn(function () use ($acc, $email) {
                return $acc->upsertEmailUser($email);
            }, $email, Accounts::isAllowlisted($email));

        case 'logout':
            tc_require_method('POST');
            $ctx = tc_require_auth(false);
            $acc->deleteSession($ctx['token_hash']);
            Accounts::clearCookies();
            tc_respond(['ok' => true]);

        case 'me':
            $ctx = tc_require_auth(false);
            tc_respond(['ok' => true] + tc_me($ctx, $acc));

        case 'switch':
            tc_require_method('POST');
            $ctx = tc_require_auth(false);
            $in = tc_body();
            $cid = tc_id($in['collection_id'] ?? null);
            if ($cid === null || $acc->role($ctx['user_id'], $cid) === null) {
                tc_fail('You aren\'t a member of that collection.', 404);
            }
            $acc->setSessionCollection($ctx['token_hash'], $cid);
            tc_respond(['ok' => true]);

        case 'members':
            $ctx = tc_require_auth();
            tc_respond(['ok' => true, 'members' => $acc->members($ctx['collection_id'])]);

        case 'add_member':
            tc_require_method('POST');
            $ctx = tc_require_auth();
            $requireOwner($ctx);
            $in = tc_body();
            $email = strtolower(tc_text($in['email'] ?? '', 254));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                tc_fail('Enter a full email address, like name@gmail.com.', 400);
            }
            try {
                $id = $acc->addMember($ctx['collection_id'], $email);
            } catch (RangeException $e) {
                tc_fail($e->getMessage(), 409);
            }
            if ($id === null) {
                tc_fail($email . ' already has access.', 409);
            }
            tc_respond(['ok' => true, 'members' => $acc->members($ctx['collection_id'])]);

        case 'remove_member':
            // Owners can remove anyone but themselves; members can remove themselves (leave).
            tc_require_method('POST');
            $ctx = tc_require_auth();
            $in = tc_body();
            $mid = tc_id($in['member_id'] ?? null);
            $m = $mid !== null ? $acc->member($ctx['collection_id'], $mid) : null;
            if (!$m) {
                tc_fail('That person isn\'t in this collection.', 404);
            }
            $self = $m['user_id'] !== null && (int)$m['user_id'] === $ctx['user_id'];
            if ($m['role'] === 'owner') {
                tc_fail('The owner can\'t be removed.', 400);
            }
            if (!$self) {
                $requireOwner($ctx);
            }
            $acc->removeMember($mid);
            tc_respond(['ok' => true, 'left' => $self]);

        case 'rename':
            tc_require_method('POST');
            $ctx = tc_require_auth();
            $requireOwner($ctx);
            $in = tc_body();
            $name = tc_text($in['name'] ?? '', 200);
            $len = tc_strlen($name);
            if ($len < 1 || $len > 60) {
                tc_fail('Collection names must be 1 to 60 characters.', 400);
            }
            $acc->renameCollection($ctx['collection_id'], $name);
            tc_respond(['ok' => true]);

        case 'delete_collection':
            // Owner only, and the page must send the collection's exact name as confirmation.
            tc_require_method('POST');
            $ctx = tc_require_auth();
            $requireOwner($ctx);
            $in = tc_body();
            $cid = (int)$ctx['collection_id'];
            $current = null;
            foreach ($acc->memberships($ctx['user_id']) as $m) {
                if ($m['id'] === $cid) {
                    $current = $m;
                }
            }
            if ($current === null || !is_string($in['confirm_name'] ?? null) || trim($in['confirm_name']) !== $current['name']) {
                tc_fail('Type the collection\'s name exactly to delete it.', 400);
            }
            $acc->deleteCollection($cid);
            tc_respond(['ok' => true]);

        case 'create_collection':
            // A new drawer of one of the kinds this install offers. Its creator owns it,
            // and the browser switches to it.
            tc_require_method('POST');
            $ctx = tc_require_auth(false);
            $in = tc_body();
            $name = tc_text($in['name'] ?? '', 200);
            $len = tc_strlen($name);
            if ($len < 1 || $len > 60) {
                tc_fail('Collection names must be 1 to 60 characters.', 400);
            }
            $kind = is_string($in['kind'] ?? null) ? $in['kind'] : '';
            if (!isset(Kinds::enabled()[$kind])) {
                tc_fail('That kind of collection isn\'t available here.', 400);
            }
            if (count($acc->memberships($ctx['user_id'])) >= 50) {
                tc_fail('That\'s a lot of collections. Remove one before adding another.', 409);
            }
            $cid = $acc->createCollection($ctx['user_id'], $ctx['email'], $name, $kind);
            $acc->setSessionCollection($ctx['token_hash'], $cid);
            tc_respond(['ok' => true, 'collection_id' => $cid]);

        default:
            tc_fail('Unknown action.', 404);
    }
} catch (Throwable $e) {
    tc_fail('Something went wrong.', 500, $e);
}
