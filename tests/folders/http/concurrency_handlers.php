<?php

declare(strict_types=1);

/**
 * Concurrency scenario commands for tests/folders/http/concurrency.py.
 * Requires fixture.php bootstrap ($db, $manager, $showcaseId, $insertEntry, $check globals/helpers).
 */

use MyShowcase\Enum\FolderVisibilities;
use MyShowcase\Util\BuildShowcase;

use function MyShowcase\Plugin\Functions\showcaseDelete;

$concurrencyMember = static function () use ($db): int {
    $uid = (int)$db->fetch_field($db->simple_select('users', 'uid', "username='conc_member'", ['limit' => 1]), 'uid');

    if ($uid > 0) {
        return $uid;
    }

    require_once MYBB_ROOT . 'inc/datahandlers/user.php';
    $password = bin2hex(random_bytes(10));
    $handler = new UserDataHandler('insert');
    $handler->set_data([
        'username' => 'conc_member', 'password' => $password, 'password2' => $password,
        'email' => 'conc@example.localhost', 'email2' => 'conc@example.localhost',
        'usergroup' => 2, 'regip' => '127.0.0.1',
    ]);
    $handler->validate_user() && $handler->insert_user();

    return (int)$db->fetch_field($db->simple_select('users', 'uid', "username='conc_member'"), 'uid');
};

$readState = static function (string $path): array {
    return is_file($path) ? (json_decode((string)file_get_contents($path), true) ?: []) : [];
};

$writeState = static function (string $path, array $state): void {
    file_put_contents($path, json_encode($state, JSON_UNESCAPED_SLASHES));
};

$appendOutcome = static function (string $path, array $row) use ($readState, $writeState): void {
    $state = $readState($path);
    $state['outcomes'] ??= [];
    $state['outcomes'][] = $row;
    $writeState($path, $state);
};

if ($command === 'concurrency-setup') {
        $scenario = $argv[2] ?? '';
        $statePath = $argv[3] ?? '';
        $gallery = (int)$showcaseId('gallery');
        $uid = $concurrencyMember();
        $mg = $manager('gallery');
        $state = ['scenario' => $scenario, 'gallery' => $gallery, 'uid' => $uid, 'outcomes' => []];

        match ($scenario) {
            'C01' => (static function () use ($db, $gallery, $uid, $state, $writeState, $statePath): void {
                $db->update_query('myshowcase_config', ['folders_max_per_user' => 1], "showcase_id='{$gallery}'");
                $db->delete_query('myshowcase_folder_entries', "folder_id IN (SELECT folder_id FROM {$db->table_prefix}myshowcase_folders WHERE showcase_id='{$gallery}')");
                $db->delete_query('myshowcase_folders', "showcase_id='{$gallery}' AND user_id='{$uid}'");
                $writeState($statePath, $state);
            })(),
            'C02' => (static function () use ($db, $gallery, $mg, $uid, $insertEntry, $state, $writeState, $statePath): void {
                $db->update_query('myshowcase_config', ['folders_multiple_membership' => 0], "showcase_id='{$gallery}'");
                $f1 = (int)$mg->createFolder($uid, 'Conc A');
                $f2 = (int)$mg->createFolder($uid, 'Conc B');
                $entry = $insertEntry($gallery, $uid, 0, 'conc-entry');
                $state['folder_a'] = $f1;
                $state['folder_b'] = $f2;
                $state['entry_id'] = $entry;
                $writeState($statePath, $state);
            })(),
            'C03' => (static function () use ($mg, $uid, $gallery, $insertEntry, $state, $writeState, $statePath): void {
                $folder = (int)$mg->createFolder($uid, 'Dup target');
                $entry = $insertEntry($gallery, $uid, 0, 'dup-entry');
                $state['folder_id'] = $folder;
                $state['entry_id'] = $entry;
                $writeState($statePath, $state);
            })(),
            'C04' => (static function () use ($db, $gallery, $uid, $state, $writeState, $statePath): void {
                $db->update_query('myshowcase_config', ['folders_max_per_user' => 0], "showcase_id='{$gallery}'");
                $db->delete_query('myshowcase_folders', "showcase_id='{$gallery}' AND user_id='{$uid}'");
                $writeState($statePath, $state);
            })(),
            'C05' => (static function () use ($mg, $uid, $gallery, $insertEntry, $state, $writeState, $statePath): void {
                $folder = (int)$mg->createFolder($uid, 'Race folder');
                $entry = $insertEntry($gallery, $uid, 0, 'race-entry');
                $state['folder_id'] = $folder;
                $state['entry_id'] = $entry;
                $writeState($statePath, $state);
            })(),
            'C06' => (static function () use ($mg, $uid, $gallery, $insertEntry, $state, $writeState, $statePath): void {
                $folder = (int)$mg->createFolder($uid, 'Entry race');
                $entry = $insertEntry($gallery, $uid, 0, 'del-entry');
                $mg->addEntryToFolder($folder, $entry);
                $state['folder_id'] = $folder;
                $state['entry_id'] = $entry;
                $writeState($statePath, $state);
            })(),
            'C07' => (static function () use ($db, $gallery, $uid, $state, $writeState, $statePath): void {
                $db->delete_query('myshowcase_folder_entries', "folder_id IN (SELECT folder_id FROM {$db->table_prefix}myshowcase_folders WHERE showcase_id='{$gallery}')");
                $db->delete_query('myshowcase_folders', "showcase_id='{$gallery}'");
                $writeState($statePath, $state);
            })(),
            'C08' => (static function () use ($mg, $uid, $state, $writeState, $statePath): void {
                $state['folder_id'] = (int)$mg->createFolder($uid, 'Before delete user');
                $writeState($statePath, $state);
            })(),
            'C09' => (static function () use ($mg, $uid, $gallery, $insertEntry, $state, $writeState, $statePath): void {
                $folder = (int)$mg->createFolder($uid, 'Acct race');
                $state['folder_id'] = $folder;
                $state['entry_id'] = $insertEntry($gallery, $uid, 0, 'acct-entry');
                $writeState($statePath, $state);
            })(),
            'C10' => (static function () use ($mg, $uid, $gallery, $state, $writeState, $statePath): void {
                $state['folder_a'] = (int)$mg->createFolder($uid, 'Rollback A');
                $state['folder_b'] = (int)$mg->createFolder($uid, 'Rollback B');
                $writeState($statePath, $state);
            })(),
            default => exit(2),
        };
    print(json_encode(['ok' => true, 'scenario' => $scenario], JSON_UNESCAPED_SLASHES) . "\n");
    exit(0);
}

if ($command === 'concurrency-run') {
        $scenario = $argv[2] ?? '';
        $worker = (int)($argv[3] ?? -1);
        $statePath = $argv[4] ?? '';
        $state = $readState($statePath);
        $gallery = (int)($state['gallery'] ?? 0);
        $uid = (int)($state['uid'] ?? 0);
        $mg = $manager('gallery');
        $outcome = ['worker' => $worker, 'scenario' => $scenario, 'ok' => false];

        match ($scenario) {
            'C01' => $outcome['ok'] = (int)$mg->createFolder($uid, 'Race ' . $worker) > 0,
            'C02' => $outcome['ok'] = $mg->addEntryToFolder(
                $worker === 0 ? (int)$state['folder_a'] : (int)$state['folder_b'],
                (int)$state['entry_id']
            ),
            'C03' => $outcome['ok'] = $mg->addEntryToFolder((int)$state['folder_id'], (int)$state['entry_id']),
            'C04' => $outcome['ok'] = (int)$mg->createFolder($uid, 'Append ' . $worker) > 0,
            'C05' => $outcome = $worker === 0
                ? ['worker' => 0, 'scenario' => $scenario, 'ok' => $mg->deleteFolder((int)$state['folder_id'], $uid)]
                : ['worker' => 1, 'scenario' => $scenario, 'ok' => $mg->addEntryToFolder((int)$state['folder_id'], (int)$state['entry_id'])],
            'C06' => $outcome = $worker === 0
                ? (static function () use ($gallery, $state): array {
                    (new BuildShowcase())->getShowcase($gallery)->context->entries_manager->deleteEntry((int)$state['entry_id']);

                    return ['worker' => 0, 'scenario' => 'C06', 'ok' => true];
                })()
                : ['worker' => 1, 'scenario' => $scenario, 'ok' => $mg->addEntryToFolder((int)$state['folder_id'], (int)$state['entry_id'])],
            'C07' => $outcome = $worker === 0
                ? ['worker' => 0, 'scenario' => $scenario, 'ok' => showcaseDelete($gallery)]
                : ['worker' => 1, 'scenario' => $scenario, 'ok' => (int)$mg->createFolder($uid, 'Late folder') > 0],
            'C08' => $outcome = $worker === 0
                ? (static function () use ($state): array {
                    require_once MYBB_ROOT . 'inc/datahandlers/user.php';
                    $user = get_user_by_username('conc_member');
                    $handler = new UserDataHandler('delete');

                    return [
                        'worker' => 0,
                        'scenario' => 'C08',
                        'ok' => (bool)$handler->delete_user([(int)$user['uid']], 1),
                    ];
                })()
                : ['worker' => 1, 'scenario' => $scenario, 'ok' => (int)$mg->createFolder($uid, 'Race create') > 0],
            'C09' => $outcome = $worker === 0
                ? (static function () use ($state, $uid, $mg): array {
                    require_once MYBB_ROOT . 'inc/datahandlers/user.php';
                    $user = get_user_by_username('conc_member');
                    $handler = new UserDataHandler('delete');

                    return [
                        'worker' => 0,
                        'scenario' => 'C09',
                        'ok' => (bool)$handler->delete_user([(int)$user['uid']], 1),
                    ];
                })()
                : ['worker' => 1, 'scenario' => $scenario, 'ok' => $mg->addEntryToFolder((int)$state['folder_id'], (int)$state['entry_id'])],
            'C10' => $outcome = $worker === 0
                ? ['worker' => 0, 'scenario' => $scenario, 'ok' => !$mg->reorderFolders([(int)$state['folder_a'], 999999], $uid)]
                : ['worker' => 1, 'scenario' => $scenario, 'ok' => $mg->updateFolderMetadata(
                    (int)$state['folder_a'],
                    $uid,
                    'Rollback A',
                    'ok',
                    FolderVisibilities::Public
                )],
            default => exit(2),
        };

        $appendOutcome($statePath, $outcome);
    print(json_encode($outcome, JSON_UNESCAPED_SLASHES) . "\n");
    exit(0);
}

if ($command === 'concurrency-verify') {
        $scenario = $argv[2] ?? '';
        $statePath = $argv[3] ?? '';
        $state = $readState($statePath);
        $gallery = (int)($state['gallery'] ?? 0);
        $uid = (int)($state['uid'] ?? 0);
        $ok = false;

        match ($scenario) {
            'C01' => $ok = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "showcase_id='{$gallery}' AND user_id='{$uid}'"),
                'c'
            ) <= 1,
            'C02' => $ok = (int)$db->fetch_field(
                $db->simple_select(
                    'myshowcase_folder_entries',
                    'COUNT(folder_entry_id) AS c',
                    "entry_id='{$state['entry_id']}' AND folder_id IN ('{$state['folder_a']}','{$state['folder_b']}')"
                ),
                'c'
            ) === 1,
            'C03' => $ok = (int)$db->fetch_field(
                $db->simple_select(
                    'myshowcase_folder_entries',
                    'COUNT(folder_entry_id) AS c',
                    "folder_id='{$state['folder_id']}' AND entry_id='{$state['entry_id']}'"
                ),
                'c'
            ) === 1,
            'C04' => $ok = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "showcase_id='{$gallery}' AND user_id='{$uid}' AND name LIKE 'Append %'"),
                'c'
            ) === 2,
            'C05' => $ok = (int)$db->fetch_field(
                $db->simple_select(
                    'myshowcase_folder_entries',
                    'COUNT(folder_entry_id) AS c',
                    "folder_id='{$state['folder_id']}'"
                ),
                'c'
            ) === 0,
            'C06' => $ok = (int)$db->fetch_field(
                $db->simple_select(
                    'myshowcase_folder_entries',
                    'COUNT(folder_entry_id) AS c',
                    "entry_id='{$state['entry_id']}'"
                ),
                'c'
            ) === 0,
            'C07' => $ok = !$db->table_exists("myshowcase_folders")
                || (int)$db->fetch_field(
                    $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "showcase_id='{$gallery}'"),
                    'c'
                ) === 0,
            'C08', 'C09' => $ok = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "user_id='{$uid}'"),
                'c'
            ) === 0,
            'C10' => $ok = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folders', 'display_order', "folder_id='{$state['folder_a']}'"),
                'display_order'
            ) < 2,
            default => exit(2),
        };

    print(json_encode(['scenario' => $scenario, 'engine' => (string)$db->type, 'ok' => $ok], JSON_UNESCAPED_SLASHES) . "\n");
    exit($ok ? 0 : 1);
}