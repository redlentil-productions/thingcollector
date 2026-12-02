<?php
/** The signed-in person's own account: photo reading (key, credit, usage), download everything, or delete it all. */
require __DIR__ . '/bootstrap.php';

$action = $_GET['action'] ?? '';

try {
    $db = Database::connection();
    $acc = new Accounts($db);

    switch ($action) {
        case 'export':
            // A ZIP of every collection they can open (one CSV each, the same columns as a
            // collection's own export), their locations, and an account summary.
            $ctx = tc_require_auth(false);
            if (!class_exists('ZipArchive')) {
                tc_fail('This server can\'t make ZIP files (PHP\'s zip extension is off). Export each collection as CSV instead.', 500);
            }
            $uid = (int)$ctx['user_id'];
            $user = $acc->user($uid);
            $tmp = tempnam(sys_get_temp_dir(), 'tc-export-');
            $zip = new ZipArchive();
            if ($tmp === false || $zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create the export file.');
            }
            $summary = [
                'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'account' => ['email' => $user['email'], 'name' => $user['name'], 'signed_up' => $user['created_at'], 'last_sign_in' => $user['last_login_at']],
                'collections' => [],
            ];
            $used = [];
            foreach ($acc->memberships($uid) as $c) {
                $base = tc_zip_name($c['name'], $c['id'], $used);
                $file = 'collections/' . $base . '.csv';
                $e = (new InventoryRepository($db, $c['id']))->export();
                $zip->addFromString($file, tc_csv($e['header'], $e['rows']));
                // Photos kept on its cards: "photos/Guitars/Gibson Les Paul Standard 14-1.jpg".
                $ph = $db->prepare('SELECT p.file, p.item_id, i.title FROM photos p JOIN items i ON i.id = p.item_id
                    WHERE p.collection_id = :c ORDER BY p.item_id, p.position, p.id');
                $ph->execute([':c' => $c['id']]);
                $n = [];
                foreach ($ph->fetchAll() as $p) {
                    $path = Photos::path((string)$p['file'], false);
                    if (is_file($path)) {
                        $k = (int)$p['item_id'];
                        $n[$k] = ($n[$k] ?? 0) + 1;
                        $none = [];
                        $zip->addFile($path, 'photos/' . $base . '/' . tc_zip_name((string)$p['title'] . ' ' . $k . '-' . $n[$k], $k, $none) . '.jpg');
                    }
                }
                $entry = ['name' => $c['name'], 'kind' => $c['kind'], 'role' => $c['role'], 'items' => $c['item_count'], 'file' => $file];
                if ($c['role'] === 'owner') {
                    $entry['shared_with'] = array_values(array_map(function ($m) {
                        return $m['email'];
                    }, array_filter($acc->members($c['id']), function ($m) {
                        return $m['role'] !== 'owner';
                    })));
                }
                $summary['collections'][] = $entry;
            }
            $locs = $acc->ownLocations($uid);
            $zip->addFromString('locations.csv', tc_csv(['Location', 'Inside', 'Note', 'Shared with', 'Added'], array_map(function ($l) {
                return [$l['name'], $l['inside'], $l['note'], $l['shared_with'], $l['created_at']];
            }, $locs)));
            $usage = (new PhotoBilling($db, $uid, (string)$user['email']))->history(10000);
            $zip->addFromString('photo-credit.csv', tc_csv(['Date', 'What', 'Paid by', 'Collection', 'API cost (USD)', 'Credit change (USD)', 'Model', 'Input tokens', 'Output tokens', 'Note'],
                array_map(function ($r) {
                    $usd = function ($m) { return $m === null ? '' : number_format($m / PhotoBilling::MICROS, 6, '.', ''); };
                    return [$r['created_at'], $r['entry'], (string)$r['paid_by'], (string)$r['collection'], $usd($r['api_cost_micros']),
                        $usd((int)$r['amount_micros']), (string)$r['model'], (string)$r['input_tokens'], (string)$r['output_tokens'], (string)$r['note']];
                }, $usage)));
            $zip->addFromString('account.json', json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $zip->addFromString('README.txt', "Everything Thing Collector holds for " . $user['email'] . ", exported " . $summary['exported_at'] . ".\n\n"
                . "collections/  one spreadsheet (CSV) per collection you own or that is shared with you\n"
                . "photos/  photos kept on cards, one folder per collection, named after the card and its number\n"
                . "locations.csv  your locations\n"
                . "photo-credit.csv  photos you read, what each cost, and credit added (your API key, if saved, is not included)\n"
                . "account.json  your account, and who each of your collections is shared with\n"
                . "(locations.csv says which place each one is inside, and who each place is shared with.)\n");
            $zip->close();
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="thing-collector-' . gmdate('Y-m-d') . '.zip"');
            header('Content-Length: ' . filesize($tmp));
            header('Cache-Control: no-store');
            readfile($tmp);
            @unlink($tmp);
            exit;

        case 'photo':
            // Photo reading for the account page: their key (only a hint of it), credit, usage.
            $ctx = tc_require_auth(false);
            $bill = new PhotoBilling($db, (int)$ctx['user_id'], (string)$ctx['email']);
            tc_respond(['ok' => true] + tc_photo_out($bill));

        case 'save_key':
            tc_require_method('POST');
            $ctx = tc_require_auth(false);
            if (!PhotoBilling::ownKeysAllowed()) {
                tc_fail('This site can\'t store API keys (TC_SECRET_KEY isn\'t set).', 400);
            }
            $key = trim((string)(tc_body()['key'] ?? ''));
            if (!PhotoBilling::plausibleKey($key)) {
                tc_fail('That doesn\'t look like an Anthropic API key. They start with sk-ant-.', 400);
            }
            // Ask Anthropic before saving. Listing models is free and needs a working key.
            try {
                $res = HttpClient::get(rtrim(TC_ANTHROPIC_BASE, '/') . '/models?limit=1',
                    ['x-api-key' => $key, 'anthropic-version' => LabelReader::API_VERSION]);
            } catch (UpstreamException $e) {
                tc_fail('Couldn\'t reach Anthropic to check the key. Try again.', 502, $e);
            }
            if ($res['status'] === 401 || $res['status'] === 403) {
                tc_fail('Anthropic says that key isn\'t valid. Check you copied all of it.', 400);
            }
            if ($res['status'] !== 200) {
                tc_fail('Couldn\'t check the key (Anthropic answered ' . $res['status'] . '). Try again.', 502);
            }
            $bill = new PhotoBilling($db, (int)$ctx['user_id'], (string)$ctx['email']);
            $bill->saveKey($key);
            tc_respond(['ok' => true] + tc_photo_out($bill));

        case 'remove_key':
            tc_require_method('POST');
            $ctx = tc_require_auth(false);
            $bill = new PhotoBilling($db, (int)$ctx['user_id'], (string)$ctx['email']);
            $bill->removeKey();
            tc_respond(['ok' => true] + tc_photo_out($bill));

        case 'grant_credit':
            // Site admins (TC_ADMIN_EMAILS) add credit by hand, until buying it is possible.
            tc_require_method('POST');
            $ctx = tc_require_auth(false);
            $bill = new PhotoBilling($db, (int)$ctx['user_id'], (string)$ctx['email']);
            if (!$bill->isAdmin()) {
                tc_fail('Only the site\'s admins can add credit.', 403);
            }
            $in = tc_body();
            $dollars = is_numeric($in['amount'] ?? null) ? (float)$in['amount'] : 0.0;
            try {
                PhotoBilling::grant($db, (int)$ctx['user_id'], (string)($in['email'] ?? ''),
                    (int)round($dollars * PhotoBilling::MICROS), tc_text($in['note'] ?? '', 200));
            } catch (InvalidArgumentException $e) {
                tc_fail($e->getMessage(), 400);
            }
            tc_respond(['ok' => true] + tc_photo_out($bill));

        case 'delete':
            // Everything goes: collections they own (shared or not, with their inventories),
            // their places in other people's collections, their locations and sign-ins.
            // The page must send the account's email address as confirmation.
            tc_require_method('POST');
            $ctx = tc_require_auth(false);
            $in = tc_body();
            if (!is_string($in['confirm_email'] ?? null) || strcasecmp(trim($in['confirm_email']), (string)$ctx['email']) !== 0) {
                tc_fail('Type your email address exactly to delete your account.', 400);
            }
            $acc->deleteAccount((int)$ctx['user_id'], (string)$ctx['email']);
            Photos::sweep($db); // photos on the cards of the collections they owned
            Accounts::clearCookies();
            tc_respond(['ok' => true]);

        default:
            tc_fail('Unknown action.', 404);
    }
} catch (Throwable $e) {
    tc_fail('Something went wrong.', 500, $e);
}

/** Photo reading, as the account page shows it. Never includes the key itself. */
function tc_photo_out(PhotoBilling $bill): array
{
    $hist = array_map(function ($r) {
        return [
            'id' => (int)$r['id'], 'entry' => $r['entry'], 'pending' => $r['status'] === 'hold', 'paid_by' => $r['paid_by'],
            'amount_micros' => (int)$r['amount_micros'], 'api_cost_micros' => $r['api_cost_micros'] !== null ? (int)$r['api_cost_micros'] : null,
            'collection' => $r['collection'], 'kind' => $r['kind'], 'note' => $r['note'], 'created_at' => $r['created_at'],
        ];
    }, $bill->history(50));
    return [
        'own_keys_allowed' => PhotoBilling::ownKeysAllowed(),
        'site_key' => PhotoBilling::siteKey() !== '',
        'billing' => PhotoBilling::billingOn(),
        'markup_percent' => (int)round(PhotoBilling::markup() * 100),
        'reserve_micros' => PhotoBilling::reserve(),
        'key_hint' => $bill->keyHint(),
        'balance_micros' => $bill->balance(),
        'admin' => $bill->isAdmin(),
        'history' => $hist,
        'photo' => $bill->availability(),
    ];
}
