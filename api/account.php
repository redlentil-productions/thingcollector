<?php
/** The signed-in person's own account: download everything, or delete it all. */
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
                $file = 'collections/' . tc_zip_name($c['name'], $c['id'], $used) . '.csv';
                $e = (new InventoryRepository($db, $c['id']))->export();
                $zip->addFromString($file, tc_csv($e['header'], $e['rows']));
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
            $zip->addFromString('account.json', json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $zip->addFromString('README.txt', "Everything Thing Collector holds for " . $user['email'] . ", exported " . $summary['exported_at'] . ".\n\n"
                . "collections/  one spreadsheet (CSV) per collection you own or that is shared with you\n"
                . "locations.csv  your locations\n"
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
            Accounts::clearCookies();
            tc_respond(['ok' => true]);

        default:
            tc_fail('Unknown action.', 404);
    }
} catch (Throwable $e) {
    tc_fail('Something went wrong.', 500, $e);
}
