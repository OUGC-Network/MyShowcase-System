<?php

declare(strict_types=1);

/**
 * Concurrency scenario commands for tests/folders/http/concurrency.py.
 */

use MyShowcase\Enum\FolderVisibilities;
use MyShowcase\Repository\FoldersRepository;
use MyShowcase\Util\BuildShowcase;

use function MyShowcase\Plugin\Functions\showcaseDataTableExists;
use function MyShowcase\Plugin\Functions\showcaseDelete;

require_once __DIR__ . '/concurrency_sync.inc.php';

$concurrencyMember = static function (bool $recreate = false) use ($db): int {
    $existing = (int)$db->fetch_field(
        $db->simple_select('users', 'uid', "username='conc_member'", ['limit' => 1]),
        'uid'
    );

    if ($existing > 0 && !$recreate) {
        return $existing;
    }

    if ($existing > 0) {
        require_once MYBB_ROOT . 'inc/datahandlers/user.php';
        $handler = new UserDataHandler('delete');
        $handler->delete_user([$existing], 1);
    }

    require_once MYBB_ROOT . 'inc/datahandlers/user.php';
    $password = bin2hex(random_bytes(10));
    $handler = new UserDataHandler('insert');
    $handler->set_data([
        'username' => 'conc_member', 'password' => $password, 'password2' => $password,
        'email' => 'conc@example.localhost', 'email2' => 'conc@example.localhost',
        'usergroup' => 2, 'regip' => '127.0.0.1',
    ]);

    if ($handler->validate_user()) {
        $handler->insert_user();
    }

    return (int)$db->fetch_field($db->simple_select('users', 'uid', "username='conc_member'"), 'uid');
};

$emitOutcome = static function (array $outcome, string $statePath, int $worker): void {
    concurrency_write_worker_outcome($statePath, $worker, $outcome);
    echo json_encode($outcome, JSON_UNESCAPED_SLASHES) . "\n";
};

if ($command === 'concurrency-setup') {
    $scenario = $argv[2] ?? '';
    $statePath = $argv[3] ?? '';
    $gallery = (int)$showcaseId('gallery');
    $blog = (int)$showcaseId('blog');
    $uid = $concurrencyMember();
    $mg = $manager('gallery');
    $state = ['scenario' => $scenario, 'gallery' => $gallery, 'blog' => $blog, 'uid' => $uid, 'phase' => 'a'];
    concurrency_reset_worker_outcomes($statePath);
    concurrency_write_state($statePath, $state);

    match ($scenario) {
        'C01' => (static function () use ($db, $gallery, $uid): void {
            $db->update_query('myshowcase_config', ['folders_max_per_user' => 1], "showcase_id='{$gallery}'");
            $db->delete_query('myshowcase_folder_entries', "folder_id IN (SELECT folder_id FROM {$db->table_prefix}myshowcase_folders WHERE showcase_id='{$gallery}')");
            $db->delete_query('myshowcase_folders', "showcase_id='{$gallery}' AND user_id='{$uid}'");
        })(),
        'C02' => (static function () use ($db, $gallery, $mg, $uid, $insertEntry, &$state): void {
            $db->update_query('myshowcase_config', ['folders_multiple_membership' => 0], "showcase_id='{$gallery}'");
            $state['folder_a'] = (int)$mg->createFolder($uid, 'Conc A');
            $state['folder_b'] = (int)$mg->createFolder($uid, 'Conc B');
            $state['entry_id'] = $insertEntry($gallery, $uid, 0, 'conc-entry');
        })(),
        'C03' => (static function () use ($mg, $uid, $gallery, $insertEntry, &$state): void {
            $state['folder_id'] = (int)$mg->createFolder($uid, 'Dup target');
            $state['entry_id'] = $insertEntry($gallery, $uid, 0, 'dup-entry');
        })(),
        'C04' => (static function () use ($db, $gallery, $uid, &$state): void {
            $db->update_query('myshowcase_config', ['folders_max_per_user' => 0], "showcase_id='{$gallery}'");
            $db->delete_query('myshowcase_folder_entries', "folder_id IN (SELECT folder_id FROM {$db->table_prefix}myshowcase_folders WHERE showcase_id='{$gallery}')");
            $db->delete_query('myshowcase_folders', "showcase_id='{$gallery}' AND user_id='{$uid}'");
            $state['subcase'] = '4a';
            $state['phase'] = 'a';
        })(),
        'C05' => (static function () use ($mg, $uid, $gallery, $insertEntry, &$state): void {
            $state['folder_id'] = (int)$mg->createFolder($uid, 'Race folder');
            $state['entry_id'] = $insertEntry($gallery, $uid, 0, 'race-entry');
        })(),
            'C06' => (static function () use ($manager, $mg, $uid, $gallery, $blog, $insertEntry, &$state): void {
                $shared = 42_001;
                $blogMgr = $manager('blog');
                $state['folder_id'] = (int)$mg->createFolder($uid, 'Entry race');
                $state['blog_folder_id'] = (int)$blogMgr->createFolder($uid, 'Blog C6');
                $state['entry_id'] = $insertEntry($gallery, $uid, $shared, substr(md5('c6-g'), 0, 10), true);
                $state['blog_entry_id'] = $insertEntry($blog, $uid, $shared, substr(md5('c6-b'), 0, 10), false);
                $blogMgr->addEntryToFolder((int)$state['blog_folder_id'], $shared);
            })(),
        'C07' => (static function () use ($gallery, $mg, $uid, $insertEntry, &$state): void {
            $folderId = (int)$mg->createFolder($uid, 'Predelete');
            $entryId = $insertEntry($gallery, $uid, 0, substr(md5('c7-entry'), 0, 10));
            $mg->addEntryToFolder($folderId, $entryId);
            $state['predelete_folder_id'] = $folderId;
            $state['predelete_entry_id'] = $entryId;
        })(),
        'C08' => (static function () use ($uid, &$state): void {
            $state['phase_a_uid'] = $uid;
        })(),
        'C09' => (static function () use ($mg, $uid, $gallery, $insertEntry, &$state): void {
            $state['folder_id'] = (int)$mg->createFolder($uid, 'Acct race');
            $state['entry_id'] = $insertEntry($gallery, $uid, 0, substr(md5('acct'), 0, 10));
        })(),
        'C10' => (static function () use ($mg, $uid, &$state): void {
            $state['folder_a'] = (int)$mg->createFolder($uid, 'Rollback A');
            $state['folder_b'] = (int)$mg->createFolder($uid, 'Rollback B');
        })(),
        default => exit(2),
    };

    concurrency_write_state($statePath, $state);
    echo json_encode(['ok' => true, 'scenario' => $scenario], JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

if ($command === 'concurrency-setup-b') {
    $scenario = $argv[2] ?? '';
    $statePath = $argv[3] ?? '';

    if (!in_array($scenario, ['C04', 'C08'], true)) {
        fwrite(STDERR, "unsupported setup-b scenario\n");
        exit(2);
    }

    $state = concurrency_read_state($statePath);
    $mg = $manager('gallery');
    $gallery = (int)($state['gallery'] ?? 0);
    $insertEntry = static function (int $sid, int $owner, string $tag) use ($db): int {
        $public = substr(md5($tag . microtime(true)), 0, 10);
        $now = str_contains(strtolower((string)$db->type), 'sqlite') ? (string)TIME_NOW : gmdate('Y-m-d H:i:s', TIME_NOW);
        $row = [
            'public_id' => $public,
            'entry_slug_custom' => 'c4',
            'post_hash' => $public,
            'user_id' => $owner,
            'username' => 'u' . $owner,
            'subject' => 'C4 entry',
            'message' => 'x',
            'dateline' => $now,
            'update_dateline' => $now,
            'status' => 1,
            'is_closed' => 0,
            'is_sticky' => 0,
            'views' => 0,
            'title' => 'C4 entry',
            'image' => '',
            'caption' => '',
            'category' => 1,
        ];

        return (int)$db->insert_query("myshowcase_data{$sid}", $row);
    };

    if ($scenario === 'C08') {
        $phaseAUid = (int)($state['phase_a_uid'] ?? 0);
        $uid = $concurrencyMember(true);
        $state['phase_a_uid'] = $phaseAUid;
        $state['uid'] = $uid;
        $state['phase'] = 'b';
        $state['folder_id'] = (int)$mg->createFolder($uid, 'Owned before delete');
    } else {
        $uid = (int)($state['uid'] ?? 0);
        $state['folder_id'] = (int)$mg->createFolder($uid, 'Membership seed');
        $state['entry_a'] = $insertEntry($gallery, $uid, 'c4-a');
        $state['entry_b'] = $insertEntry($gallery, $uid, 'c4-b');
        $state['subcase'] = '4b';
        $state['phase'] = 'b';
    }

    concurrency_reset_worker_outcomes($statePath);
    concurrency_write_state($statePath, $state);
    echo json_encode(['ok' => true, 'scenario' => $scenario, 'phase' => $state['phase']], JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

if ($command === 'concurrency-run') {
    $scenario = $argv[2] ?? '';
    $worker = (int)($argv[3] ?? -1);
    $statePath = $argv[4] ?? '';
    $state = concurrency_read_state($statePath);
    $gallery = (int)($state['gallery'] ?? 0);
    $blog = (int)($state['blog'] ?? 0);
    $uid = (int)($state['uid'] ?? 0);
    $mg = $manager('gallery');

    if ($scenario === '' || $worker < 0 || $state === []) {
        fwrite(STDERR, "invalid concurrency-run arguments\n");
        exit(2);
    }

    global $db;

    $sqliteStatus = [];

    if (isset($db) && str_contains(strtolower((string)$db->type), 'sqlite')) {
        concurrency_configure_sqlite_connection($db);
        $sqliteStatus = concurrency_sqlite_worker_status($db);
        $sqliteStatus['worker_configured'] = true;
        concurrency_close_sqlite_statements($db);
    }

    concurrency_operation_barrier($statePath, $worker);

    $outcome = [
        'worker' => $worker,
        'scenario' => $scenario,
        'phase' => (string)($state['phase'] ?? 'a'),
        'subcase' => (string)($state['subcase'] ?? ''),
        'ok' => false,
        'error' => '',
        'stage' => 'operation',
        'bootstrap' => 'complete',
        'sqlite' => $sqliteStatus,
    ];

    try {
        match ($scenario) {
            'C01' => $outcome['ok'] = (int)$mg->createFolder($uid, 'Race ' . $worker) > 0,
            'C02' => $outcome['ok'] = $mg->addEntryToFolder(
                $worker === 0 ? (int)$state['folder_a'] : (int)$state['folder_b'],
                (int)$state['entry_id']
            ),
            'C03' => $outcome['ok'] = $mg->addEntryToFolder((int)$state['folder_id'], (int)$state['entry_id']),
            'C04' => $outcome['ok'] = match ((string)($state['subcase'] ?? '4a')) {
                '4b' => $mg->addEntryToFolder(
                    (int)$state['folder_id'],
                    $worker === 0 ? (int)$state['entry_a'] : (int)$state['entry_b']
                ),
                default => (int)$mg->createFolder($uid, 'Append ' . $worker) > 0,
            },
            'C05' => $outcome = $worker === 0
                ? ['worker' => 0, 'scenario' => $scenario, 'phase' => $outcome['phase'], 'ok' => $mg->deleteFolder((int)$state['folder_id'], $uid), 'error' => '']
                : ['worker' => 1, 'scenario' => $scenario, 'phase' => $outcome['phase'], 'ok' => $mg->addEntryToFolder((int)$state['folder_id'], (int)$state['entry_id']), 'error' => ''],
            'C06' => $outcome = $worker === 0
                ? (static function () use ($gallery, $state, $outcome): array {
                    $deleted = (new BuildShowcase())->getShowcase($gallery)->context->entries_manager->deleteEntry((int)$state['entry_id']);

                    return ['worker' => 0, 'scenario' => 'C06', 'phase' => $outcome['phase'], 'ok' => $deleted !== false, 'error' => ''];
                })()
                : ['worker' => 1, 'scenario' => $scenario, 'phase' => $outcome['phase'], 'ok' => $mg->addEntryToFolder((int)$state['folder_id'], (int)$state['entry_id']), 'error' => ''],
            'C07' => $outcome = $worker === 0
                ? ['worker' => 0, 'scenario' => $scenario, 'phase' => $outcome['phase'], 'ok' => showcaseDelete($gallery), 'error' => '']
                : ['worker' => 1, 'scenario' => $scenario, 'phase' => $outcome['phase'], 'ok' => (int)$mg->createFolder($uid, 'Late folder') > 0, 'error' => ''],
            'C08' => $outcome = $worker === 0
                ? (static function () use ($outcome): array {
                    require_once MYBB_ROOT . 'inc/datahandlers/user.php';
                    $user = get_user_by_username('conc_member');
                    $handler = new UserDataHandler('delete');

                    return [
                        'worker' => 0,
                        'scenario' => 'C08',
                        'phase' => $outcome['phase'],
                        'ok' => (bool)$handler->delete_user([(int)$user['uid']], 1),
                        'error' => '',
                    ];
                })()
                : ['worker' => 1, 'scenario' => $scenario, 'phase' => $outcome['phase'], 'ok' => (int)$mg->createFolder($uid, 'Race create') > 0, 'error' => ''],
            'C09' => $outcome = $worker === 0
                ? (static function () use ($outcome): array {
                    require_once MYBB_ROOT . 'inc/datahandlers/user.php';
                    $user = get_user_by_username('conc_member');
                    $handler = new UserDataHandler('delete');

                    return [
                        'worker' => 0,
                        'scenario' => 'C09',
                        'phase' => $outcome['phase'],
                        'ok' => (bool)$handler->delete_user([(int)$user['uid']], 1),
                        'error' => '',
                    ];
                })()
                : ['worker' => 1, 'scenario' => $scenario, 'phase' => $outcome['phase'], 'ok' => $mg->addEntryToFolder((int)$state['folder_id'], (int)$state['entry_id']), 'error' => ''],
            'C10' => $outcome = $worker === 0
                ? (static function () use ($gallery, $mg, $state, $outcome, $scenario): array {
                    $repo = $mg->foldersRepository();
                    $repo->begin();
                    $repo->lockShowcaseConfig($gallery);
                    global $db;
                    $rollbackNow = str_contains(strtolower((string)$db->type), 'sqlite')
                        ? (string)TIME_NOW
                        : gmdate('Y-m-d H:i:s', TIME_NOW);
                    $db->update_query(
                        'myshowcase_folders',
                        ['name' => 'Txn rollback probe', 'update_dateline' => $rollbackNow],
                        "folder_id='{$state['folder_b']}'"
                    );
                    $repo->rollback();

                    return [
                        'worker' => 0,
                        'scenario' => $scenario,
                        'phase' => $outcome['phase'],
                        'ok' => !$repo->ownsTransaction(),
                        'error' => '',
                    ];
                })()
                : ['worker' => 1, 'scenario' => $scenario, 'phase' => $outcome['phase'], 'ok' => $mg->updateFolderMetadata(
                    (int)$state['folder_a'],
                    $uid,
                    'Committed name',
                    'after rollback',
                    FolderVisibilities::Public
                ), 'error' => ''],
            default => exit(2),
        };
    } catch (Throwable $exception) {
        $outcome['ok'] = false;
        $outcome['error'] = $exception->getMessage();
        $outcome['error_class'] = $exception::class;
        $outcome['sqlstate'] = (string)$exception->getCode();
        $outcome['stage'] = 'operation';
        $emitOutcome($outcome, $statePath, $worker);
        exit(1);
    }

    $emitOutcome($outcome, $statePath, $worker);
    exit(0);
}

if ($command === 'concurrency-verify') {
    $scenario = $argv[2] ?? '';
    $statePath = $argv[3] ?? '';
    $verifyPhase = $argv[4] ?? 'full';
    $state = concurrency_read_state($statePath);
    $gallery = (int)($state['gallery'] ?? 0);
    $blog = (int)($state['blog'] ?? 0);
    $uid = (int)($state['uid'] ?? 0);
    $mg = $manager('gallery');

    if ($verifyPhase === '4a' && $scenario === 'C04') {
        $phaseA = $state['subcase_4a_workers'] ?? null;

        if (!is_array($phaseA) || !isset($phaseA[0], $phaseA[1])) {
            echo json_encode(['scenario' => $scenario, 'subcase' => '4a', 'ok' => false, 'reason' => 'missing C04-A outcomes'], JSON_UNESCAPED_SLASHES) . "\n";
            exit(1);
        }

        $checks = [];
        $ok = true;
        $fail = static function (string $name, bool $condition) use (&$checks, &$ok): void {
            $checks[] = ['check' => $name, 'pass' => $condition];
            $ok = $ok && $condition;
        };
        $fail('C04-A worker0 folder append', (bool)$phaseA[0]['ok']);
        $fail('C04-A worker1 folder append', (bool)$phaseA[1]['ok']);
        $orders = [];
        $query = $db->simple_select(
            'myshowcase_folders',
            'folder_id, display_order',
            "showcase_id='{$gallery}' AND user_id='{$uid}' AND name LIKE 'Append %'",
            ['order_by' => 'display_order', 'order_dir' => 'ASC']
        );

        while ($row = $db->fetch_array($query)) {
            $orders[] = (int)$row['display_order'];
        }

        $fail('C04-A two append folders', count($orders) === 2);
        $fail('C04-A distinct folder display_order', count($orders) === count(array_unique($orders)));
        echo json_encode(['scenario' => $scenario, 'subcase' => '4a', 'ok' => $ok, 'checks' => $checks, 'workers' => $phaseA], JSON_UNESCAPED_SLASHES) . "\n";
        exit($ok ? 0 : 1);
    }

    if ($verifyPhase === 'a' && $scenario === 'C08') {
        $phaseA = $state['phase_a_workers'] ?? null;

        if (!is_array($phaseA) || !isset($phaseA[0], $phaseA[1])) {
            echo json_encode(['scenario' => $scenario, 'phase' => 'a', 'ok' => false, 'reason' => 'missing phase A outcomes'], JSON_UNESCAPED_SLASHES) . "\n";
            exit(1);
        }

        $phaseAUid = (int)($state['phase_a_uid'] ?? 0);
        $checks = [];
        $ok = true;
        $fail = static function (string $name, bool $condition) use (&$checks, &$ok): void {
            $checks[] = ['check' => $name, 'pass' => $condition];
            $ok = $ok && $condition;
        };
        $fail('phase a delete succeeded', (bool)$phaseA[0]['ok']);
        $owned = (int)$db->fetch_field(
            $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "user_id='{$phaseAUid}'"),
            'c'
        );
        $fail('phase a no folders for deleted uid', $owned === 0);
        $fail('phase a competing create does not survive', !(bool)$phaseA[1]['ok'] || $owned === 0);
        echo json_encode(['scenario' => $scenario, 'phase' => 'a', 'ok' => $ok, 'checks' => $checks], JSON_UNESCAPED_SLASHES) . "\n";
        exit($ok ? 0 : 1);
    }

    $outcomes = concurrency_read_worker_outcomes($statePath);

    if ($outcomes === null) {
        echo json_encode(['scenario' => $scenario, 'ok' => false, 'reason' => 'missing worker outcomes'], JSON_UNESCAPED_SLASHES) . "\n";
        exit(1);
    }

    [$w0, $w1] = $outcomes;
    $checks = [];
    $ok = true;

    $fail = static function (string $name, bool $condition) use (&$checks, &$ok): void {
        $checks[] = ['check' => $name, 'pass' => $condition];
        $ok = $ok && $condition;
    };

    $fail('worker0 structured output', isset($w0['worker'], $w0['scenario'], $w0['ok']));
    $fail('worker1 structured output', isset($w1['worker'], $w1['scenario'], $w1['ok']));
    $fail('worker subprocess errors empty', ($w0['error'] ?? '') === '' && ($w1['error'] ?? '') === '');

    match ($scenario) {
        'C01' => (static function () use ($db, $gallery, $uid, $w0, $w1, $fail): void {
            $success = (int)$w0['ok'] + (int)$w1['ok'];
            $fail('exactly one successful create', $success === 1);
            $fail('exactly one refusal', $success === 1);
            $final = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "showcase_id='{$gallery}' AND user_id='{$uid}'"),
                'c'
            );
            $fail('exactly one final folder', $final === 1);
        })(),
        'C02' => (static function () use ($db, $state, $w0, $w1, $fail): void {
            $success = (int)$w0['ok'] + (int)$w1['ok'];
            $fail('exactly one successful membership', $success === 1);
            $final = (int)$db->fetch_field(
                $db->simple_select(
                    'myshowcase_folder_entries',
                    'COUNT(folder_entry_id) AS c',
                    "entry_id='{$state['entry_id']}' AND folder_id IN ('{$state['folder_a']}','{$state['folder_b']}')"
                ),
                'c'
            );
            $fail('one final membership', $final === 1);
        })(),
        'C03' => (static function () use ($db, $state, $w0, $w1, $fail): void {
            $success = (int)$w0['ok'] + (int)$w1['ok'];
            $fail('exactly one successful insert', $success === 1);
            $final = (int)$db->fetch_field(
                $db->simple_select(
                    'myshowcase_folder_entries',
                    'COUNT(folder_entry_id) AS c',
                    "folder_id='{$state['folder_id']}' AND entry_id='{$state['entry_id']}'"
                ),
                'c'
            );
            $fail('one final membership pair', $final === 1);
        })(),
        'C04' => (static function () use ($db, $gallery, $uid, $state, $w0, $w1, $fail, $mg): void {
            $phaseA = $state['subcase_4a_workers'] ?? null;

            if (is_array($phaseA) && isset($phaseA[0], $phaseA[1])) {
                $fail('C04-A worker0 folder append', (bool)$phaseA[0]['ok']);
                $fail('C04-A worker1 folder append', (bool)$phaseA[1]['ok']);
                $orders = [];
                $query = $db->simple_select(
                    'myshowcase_folders',
                    'folder_id, display_order',
                    "showcase_id='{$gallery}' AND user_id='{$uid}' AND name LIKE 'Append %'",
                    ['order_by' => 'display_order', 'order_dir' => 'ASC']
                );

                while ($row = $db->fetch_array($query)) {
                    $orders[] = (int)$row['display_order'];
                }

                $fail('C04-A two append folders', count($orders) === 2);
                $fail('C04-A distinct folder display_order', count($orders) === 2 && $orders[0] < $orders[1]);
            }

            $fail('C04-B worker0 membership append', (bool)$w0['ok']);
            $fail('C04-B worker1 membership append', (bool)$w1['ok']);
            $memberships = $mg->listMembershipsOrdered((int)$state['folder_id']);
            $fail('C04-B two memberships', count($memberships) === 2);
            $memOrders = array_column($memberships, 'display_order');
            $fail('C04-B distinct membership display_order', count($memOrders) === count(array_unique($memOrders)));
        })(),
        'C05' => (static function () use ($db, $state, $w0, $w1, $fail): void {
            $fail('folder delete succeeded', (bool)$w0['ok']);
            $folderGone = $db->fetch_field(
                $db->simple_select('myshowcase_folders', 'folder_id', "folder_id='{$state['folder_id']}'"),
                'folder_id'
            );
            $fail('folder row removed', empty($folderGone));
            $memberships = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "folder_id='{$state['folder_id']}'"),
                'c'
            );
            $fail('no dangling memberships', $memberships === 0);
        })(),
        'C06' => (static function () use ($db, $gallery, $blog, $state, $w0, $w1, $fail): void {
            $sharedId = 42_001;
            $fail('entry delete reported success', (bool)$w0['ok']);
            $entryGone = !$db->fetch_field(
                $db->simple_select("myshowcase_data{$gallery}", 'entry_id', "entry_id='{$state['entry_id']}'"),
                'entry_id'
            );
            $fail('gallery entry removed', $entryGone);
            $blogEntry = (int)$db->fetch_field(
                $db->simple_select("myshowcase_data{$blog}", 'COUNT(entry_id) AS c', "entry_id='{$sharedId}'"),
                'c'
            );
            $fail('blog entry with explicit shared id preserved', $blogEntry === 1);
            $blogMembership = (int)$db->fetch_field(
                $db->simple_select(
                    'myshowcase_folder_entries',
                    'COUNT(folder_entry_id) AS c',
                    "folder_id='{$state['blog_folder_id']}' AND entry_id='{$sharedId}'"
                ),
                'c'
            );
            $fail('blog folder membership for shared id preserved', $blogMembership === 1);
            $memberships = (int)$db->fetch_field(
                $db->simple_select(
                    'myshowcase_folder_entries',
                    'COUNT(folder_entry_id) AS c',
                    "entry_id='{$state['entry_id']}' AND folder_id IN (SELECT folder_id FROM {$db->table_prefix}myshowcase_folders WHERE showcase_id='{$gallery}')"
                ),
                'c'
            );
            $fail('no gallery memberships for deleted entry', $memberships === 0);
        })(),
        'C07' => (static function () use ($db, $gallery, $state, $w0, $w1, $fail): void {
            $fail('showcase delete succeeded', (bool)$w0['ok']);
            $config = $db->fetch_field($db->simple_select('myshowcase_config', 'showcase_id', "showcase_id='{$gallery}'"), 'showcase_id');
            $fail('showcase config removed', empty($config));
            $folders = (int)$db->fetch_field($db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "showcase_id='{$gallery}'"), 'c');
            $fail('no showcase folders remain', $folders === 0);
            $fail('competing folder does not survive delete', !(bool)$w1['ok'] || $folders === 0);
            $preFolder = (int)($state['predelete_folder_id'] ?? 0);
            $preEntry = (int)($state['predelete_entry_id'] ?? 0);
            $memberships = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "folder_id='{$preFolder}'"),
                'c'
            );
            $fail('predelete folder memberships removed', $memberships === 0);
            $entries = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "entry_id='{$preEntry}' AND folder_id='{$preFolder}'"),
                'c'
            );
            $fail('predelete membership pair absent', $entries === 0);
            $fail('data table dropped', !showcaseDataTableExists($gallery));
        })(),
        'C08' => (static function () use ($db, $state, $w0, $w1, $fail): void {
            $phaseAUid = (int)($state['phase_a_uid'] ?? 0);
            $phaseA = $state['phase_a_workers'] ?? null;

            if (is_array($phaseA) && isset($phaseA[0], $phaseA[1])) {
                $fail('phase a delete succeeded', (bool)$phaseA[0]['ok']);
                $phaseAOwned = (int)$db->fetch_field(
                    $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "user_id='{$phaseAUid}'"),
                    'c'
                );
                $fail('phase a no folders for deleted uid', $phaseAOwned === 0);
                $fail('phase a competing create does not survive delete', !(bool)$phaseA[1]['ok'] || $phaseAOwned === 0);
            }

            $fail('phase b account delete succeeded', (bool)$w0['ok']);
            $conc = get_user_by_username('conc_member');
            $fail('conc_member removed', $conc === false || empty($conc['uid']));
            $owned = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "user_id='{$state['uid']}'"),
                'c'
            );
            $fail('no folders for phase b deleted user', $owned === 0);
            $fail('phase b competing create does not survive delete', !(bool)$w1['ok'] || $owned === 0);
        })(),
        'C09' => (static function () use ($db, $state, $w0, $w1, $fail): void {
            $gallery = (int)($state['gallery'] ?? 0);
            $fail('account delete succeeded', (bool)$w0['ok']);
            $folders = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "showcase_id='{$gallery}' AND user_id='{$state['uid']}'"),
                'c'
            );
            $fail('owned gallery folders removed', $folders === 0);
            $memberships = (int)$db->fetch_field(
                $db->simple_select(
                    'myshowcase_folder_entries',
                    'COUNT(folder_entry_id) AS c',
                    "folder_id='{$state['folder_id']}' OR (entry_id='{$state['entry_id']}' AND folder_id IN (SELECT folder_id FROM {$db->table_prefix}myshowcase_folders WHERE showcase_id='{$gallery}'))"
                ),
                'c'
            );
            $fail('no dangling gallery memberships', $memberships === 0);
            $fail('competing membership does not survive delete', !(bool)$w1['ok'] || $memberships === 0);
        })(),
        'C10' => (static function () use ($db, $gallery, $state, $uid, $w0, $w1, $fail, $mg): void {
            $fail('worker0 transaction rollback completed', (bool)$w0['ok']);
            $fail('concurrent metadata update succeeded', (bool)$w1['ok']);
            $rolledBack = (string)$db->fetch_field($db->simple_select('myshowcase_folders', 'name', "folder_id='{$state['folder_b']}'"), 'name');
            $fail('folder_b rollback name not committed', $rolledBack === 'Rollback B');
            $name = (string)$db->fetch_field($db->simple_select('myshowcase_folders', 'name', "folder_id='{$state['folder_a']}'"), 'name');
            $fail('folder_a metadata committed', $name === 'Committed name');
            $query = $db->simple_select(
                'myshowcase_folders',
                'folder_id, display_order',
                "showcase_id='{$gallery}' AND user_id='{$uid}' AND folder_id IN ('{$state['folder_a']}','{$state['folder_b']}')",
                ['order_by' => 'display_order', 'order_dir' => 'ASC']
            );
            $orders = [];

            while ($row = $db->fetch_array($query)) {
                $orders[] = (int)$row['display_order'];
            }

            $fail('folder ordering intact', count($orders) === 2 && $orders[0] < $orders[1]);
            $fail('subsequent mutation succeeds', $mg->updateFolderMetadata((int)$state['folder_b'], $uid, 'Rollback B final', 'ok2', FolderVisibilities::Public));
        })(),
        default => exit(2),
    };

    $payload = ['scenario' => $scenario, 'engine' => (string)$db->type, 'ok' => $ok, 'workers' => [$w0, $w1], 'checks' => $checks];
    echo json_encode($payload, JSON_UNESCAPED_SLASHES) . "\n";
    exit($ok ? 0 : 1);
}