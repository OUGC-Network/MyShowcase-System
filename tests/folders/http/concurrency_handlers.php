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

$concurrencyPhaseBMember = static function () use ($db): int {
    $existing = (int)$db->fetch_field(
        $db->simple_select('users', 'uid', "username='conc_member_b'", ['limit' => 1]),
        'uid'
    );

    if ($existing > 0) {
        require_once MYBB_ROOT . 'inc/datahandlers/user.php';
        $handler = new UserDataHandler('delete');
        $handler->delete_user([$existing], 1);
    }

    require_once MYBB_ROOT . 'inc/datahandlers/user.php';
    $password = bin2hex(random_bytes(10));
    $handler = new UserDataHandler('insert');
    $handler->set_data([
        'username' => 'conc_member_b', 'password' => $password, 'password2' => $password,
        'email' => 'memberb@example.localhost', 'email2' => 'memberb@example.localhost',
        'usergroup' => 2, 'regip' => '127.0.0.1',
    ]);

    if ($handler->validate_user()) {
        $handler->insert_user();
    }

    return (int)$db->fetch_field($db->simple_select('users', 'uid', "username='conc_member_b'"), 'uid');
};

$concurrencyControlMember = static function () use ($db): int {
    $existing = (int)$db->fetch_field(
        $db->simple_select('users', 'uid', "username='conc_control'", ['limit' => 1]),
        'uid'
    );

    if ($existing > 0) {
        return $existing;
    }

    require_once MYBB_ROOT . 'inc/datahandlers/user.php';
    $password = bin2hex(random_bytes(10));
    $handler = new UserDataHandler('insert');
    $handler->set_data([
        'username' => 'conc_control', 'password' => $password, 'password2' => $password,
        'email' => 'control@example.localhost', 'email2' => 'control@example.localhost',
        'usergroup' => 2, 'regip' => '127.0.0.1',
    ]);

    if ($handler->validate_user()) {
        $handler->insert_user();
    }

    return (int)$db->fetch_field($db->simple_select('users', 'uid', "username='conc_control'"), 'uid');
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
            'C06' => (static function () use ($db, $manager, $mg, $uid, $gallery, $blog, $insertEntry, &$state): void {
                $shared = 42_001;
                $blogMgr = $manager('blog');
                $state['folder_id'] = (int)$mg->createFolder($uid, 'Entry race');
                $state['blog_folder_id'] = (int)$blogMgr->createFolder($uid, 'Blog C6');
                $state['entry_id'] = $insertEntry($gallery, $uid, $shared, substr(md5('c6-g'), 0, 10), true);
                $state['blog_entry_id'] = $insertEntry($blog, $uid, $shared, substr(md5('c6-b'), 0, 10), false);
                $blogMgr->addEntryToFolder((int)$state['blog_folder_id'], $shared);
                $state['c06_gallery_membership_before'] = (int)$db->fetch_field(
                    $db->simple_select(
                        'myshowcase_folder_entries',
                        'COUNT(folder_entry_id) AS c',
                        "folder_id='{$state['folder_id']}' AND entry_id='{$shared}'"
                    ),
                    'c'
                );
            })(),
        'C07' => (static function () use ($gallery, $mg, $uid, $insertEntry, &$state): void {
            $folderId = (int)$mg->createFolder($uid, 'Predelete');
            $entryId = $insertEntry($gallery, $uid, 0, substr(md5('c7-entry'), 0, 10));
            $mg->addEntryToFolder($folderId, $entryId);
            $state['predelete_folder_id'] = $folderId;
            $state['predelete_entry_id'] = $entryId;
        })(),
        'C08' => (static function () use ($uid, $db, &$state): void {
            $state['phase_a_uid'] = $uid;
            $state['phase_a_uid_present_at_setup'] = (int)$db->fetch_field(
                $db->simple_select('users', 'COUNT(uid) AS c', "uid='{$uid}'"),
                'c'
            ) === 1;
        })(),
        'C09' => (static function () use ($concurrencyControlMember, $mg, $uid, $gallery, $insertEntry, &$state): void {
            $state['race_uid'] = $uid;
            $state['folder_id'] = (int)$mg->createFolder($uid, 'Acct race');
            $state['entry_id'] = $insertEntry($gallery, $uid, 0, substr(md5('acct'), 0, 10));
            $controlUid = $concurrencyControlMember();
            $state['control_uid'] = $controlUid;
            $state['control_folder_id'] = (int)$mg->createFolder($controlUid, 'C9 control');
            $state['control_entry_id'] = $insertEntry($gallery, $controlUid, 0, substr(md5('c9ctl'), 0, 10));
            $mg->addEntryToFolder((int)$state['control_folder_id'], (int)$state['control_entry_id']);
        })(),
        'C10' => (static function () use ($mg, $uid, &$state): void {
            $state['folder_a'] = (int)$mg->createFolder($uid, 'Rollback A');
            $state['folder_b'] = (int)$mg->createFolder($uid, 'Rollback B');
        })(),
        default => exit(2),
    };

    concurrency_write_state($statePath, $state);
    echo json_encode(
        ['ok' => true, 'scenario' => $scenario, 'phase' => $state['phase'] ?? 'a', 'records' => $state],
        JSON_UNESCAPED_SLASHES
    ) . "\n";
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
        $uid = $concurrencyPhaseBMember();
        $state['phase_a_uid'] = $phaseAUid;
        $state['phase_b_uid'] = $uid;
        $state['uid'] = $uid;
        $state['phase'] = 'b';
        $state['phase_b_username'] = 'conc_member_b';
        $state['phase_b_uid_present_at_setup'] = (int)$db->fetch_field(
            $db->simple_select('users', 'COUNT(uid) AS c', "uid='{$uid}'"),
            'c'
        ) === 1;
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
    echo json_encode(
        ['ok' => true, 'scenario' => $scenario, 'phase' => $state['phase'], 'records' => $state],
        JSON_UNESCAPED_SLASHES
    ) . "\n";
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
        concurrency_assert_sqlite_worker_ready($db, (string)(getcwd() ?: '.'));
        $sqliteStatus = concurrency_sqlite_worker_status($db);
        $sqliteStatus['worker_configured'] = true;
        concurrency_close_sqlite_statements($db);
    }

    concurrency_operation_barrier($statePath, $worker);

    $raceOrder = (string)($state['race_order'] ?? 'concurrent');
    $runPhase = (string)($state['phase'] ?? 'a');

  if ($raceOrder === 'contention_config_lock' && $worker === 1 && in_array($scenario, ['C08', 'C09'], true)) {
        require_once __DIR__ . '/contention_folders_repository.php';
        $showcaseEntity = (new BuildShowcase())->getShowcase($gallery)->showcase;
        $contentionRepo = new \MyShowcase\Tests\Folders\Http\ContentionFoldersRepository($db, $showcaseEntity, $statePath, $runPhase);
        $foldersProperty = (new ReflectionClass(\MyShowcase\Service\FoldersManager::class))->getProperty('folders');
        $foldersProperty->setAccessible(true);
        $foldersProperty->setValue($mg, $contentionRepo);
    }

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
        'driver' => concurrency_driver_metadata($db),
        'race_order' => $raceOrder,
    ];

    try {
        if (in_array($scenario, ['C08', 'C09'], true) && str_contains(strtolower((string)$db->type), 'sqlite')) {
            concurrency_configure_sqlite_connection($db);
            concurrency_close_sqlite_statements($db);
        }

        concurrency_account_race_wait($statePath, $worker, $raceOrder, $runPhase);

        $patch = match ($scenario) {
            'C01' => ['ok' => (int)$mg->createFolder($uid, 'Race ' . $worker) > 0, 'operation' => 'createFolder'],
            'C02' => [
                'ok' => $mg->addEntryToFolder(
                    $worker === 0 ? (int)$state['folder_a'] : (int)$state['folder_b'],
                    (int)$state['entry_id']
                ),
                'operation' => 'addEntryToFolder',
            ],
            'C03' => ['ok' => $mg->addEntryToFolder((int)$state['folder_id'], (int)$state['entry_id']), 'operation' => 'addEntryToFolder'],
            'C04' => match ((string)($state['subcase'] ?? '4a')) {
                '4b' => [
                    'ok' => $mg->addEntryToFolder(
                        (int)$state['folder_id'],
                        $worker === 0 ? (int)$state['entry_a'] : (int)$state['entry_b']
                    ),
                    'operation' => 'addEntryToFolder',
                ],
                default => ['ok' => (int)$mg->createFolder($uid, 'Append ' . $worker) > 0, 'operation' => 'createFolder'],
            },
            'C05' => $worker === 0
                ? ['ok' => $mg->deleteFolder((int)$state['folder_id'], $uid), 'operation' => 'deleteFolder']
                : ['ok' => $mg->addEntryToFolder((int)$state['folder_id'], (int)$state['entry_id']), 'operation' => 'addEntryToFolder'],
            'C06' => $worker === 0
                ? (static function () use ($gallery, $state): array {
                    $deleted = (new BuildShowcase())->getShowcase($gallery)->entries_manager->deleteEntry((int)$state['entry_id']);

                    return ['ok' => $deleted !== false, 'operation' => 'deleteEntry', 'target_entry_id' => (int)$state['entry_id']];
                })()
                : ['ok' => $mg->addEntryToFolder((int)$state['folder_id'], (int)$state['entry_id']), 'operation' => 'addEntryToFolder'],
            'C07' => $worker === 0
                ? ['ok' => showcaseDelete($gallery), 'operation' => 'showcaseDelete']
                : ['ok' => (int)$mg->createFolder($uid, 'Late folder') > 0, 'operation' => 'createFolder'],
            'C08' => $worker === 0
                ? (static function () use ($state, $statePath, $runPhase): array {
                    require_once MYBB_ROOT . 'inc/datahandlers/user.php';
                    global $db;
                    concurrency_configure_sqlite_connection($db);
                    $targetUid = (int)($state['uid'] ?? 0);

                    if ($targetUid < 1) {
                        $username = ((string)($state['phase'] ?? 'a')) === 'b' ? 'conc_member_b' : 'conc_member';
                        $user = get_user_by_username($username);
                        $targetUid = (int)($user['uid'] ?? 0);
                    }

                    concurrency_account_race_mark($statePath, 0, 'delete_in_progress', $runPhase);
                    $handler = new UserDataHandler('delete');
                    $ok = (bool)$handler->delete_user([$targetUid], 1);
                    concurrency_account_race_mark($statePath, 0, 'delete_done', $runPhase);

                    return [
                        'ok' => $ok,
                        'operation' => 'UserDataHandler::delete_user',
                        'target_uid' => $targetUid,
                        'gallery_id' => (int)($state['gallery'] ?? 0),
                        'driver' => concurrency_driver_metadata($db),
                        'post_op_db' => concurrency_contention_db_snapshot($db, $targetUid, (int)($state['gallery'] ?? 0)),
                    ];
                })()
                : (static function () use ($mg, $uid, $statePath, $runPhase): array {
                    concurrency_account_race_mark($statePath, 1, 'folder_in_progress', $runPhase);
                    $folderId = (int)$mg->createFolder($uid, 'Race create');
                    concurrency_account_race_mark($statePath, 1, 'folder_done', $runPhase);

                    return ['ok' => $folderId > 0, 'operation' => 'createFolder', 'folder_id' => $folderId];
                })(),
            'C09' => $worker === 0
                ? (static function () use ($state, $statePath, $runPhase): array {
                    require_once MYBB_ROOT . 'inc/datahandlers/user.php';
                    global $db;
                    concurrency_configure_sqlite_connection($db);
                    $targetUid = (int)($state['race_uid'] ?? $state['uid'] ?? 0);
                    concurrency_account_race_mark($statePath, 0, 'delete_in_progress', $runPhase);
                    $handler = new UserDataHandler('delete');
                    $ok = (bool)$handler->delete_user([$targetUid], 1);
                    concurrency_account_race_mark($statePath, 0, 'delete_done', $runPhase);

                    return [
                        'ok' => $ok,
                        'operation' => 'UserDataHandler::delete_user',
                        'target_uid' => $targetUid,
                        'gallery_id' => (int)($state['gallery'] ?? 0),
                        'driver' => concurrency_driver_metadata($db),
                        'post_op_db' => concurrency_contention_db_snapshot($db, $targetUid, (int)($state['gallery'] ?? 0)),
                    ];
                })()
                : (static function () use ($mg, $state, $statePath, $runPhase): array {
                    concurrency_account_race_mark($statePath, 1, 'folder_in_progress', $runPhase);
                    $ok = $mg->addEntryToFolder((int)$state['folder_id'], (int)$state['entry_id']);
                    concurrency_account_race_mark($statePath, 1, 'folder_done', $runPhase);

                    return ['ok' => $ok, 'operation' => 'addEntryToFolder'];
                })(),
            'C10' => $worker === 0
                ? (static function () use ($gallery, $mg, $state): array {
                    global $db;
                    $repo = $mg->foldersRepository();
                    $originalName = (string)$db->fetch_field(
                        $db->simple_select('myshowcase_folders', 'name', "folder_id='{$state['folder_b']}'"),
                        'name'
                    );
                    $repo->begin();
                    $repo->lockShowcaseConfig($gallery);
                    $rollbackNow = str_contains(strtolower((string)$db->type), 'sqlite')
                        ? (string)TIME_NOW
                        : gmdate('Y-m-d H:i:s', TIME_NOW);
                    $db->update_query(
                        'myshowcase_folders',
                        ['name' => 'Txn rollback probe', 'update_dateline' => $rollbackNow],
                        "folder_id='{$state['folder_b']}'"
                    );
                    $stagedName = (string)$db->fetch_field(
                        $db->simple_select('myshowcase_folders', 'name', "folder_id='{$state['folder_b']}'"),
                        'name'
                    );
                    $repo->rollback();

                    return [
                        'ok' => !$repo->ownsTransaction(),
                        'operation' => 'repository_rollback_probe',
                        'staged_folder_b_name' => $stagedName,
                        'original_folder_b_name' => $originalName,
                    ];
                })()
                : [
                    'ok' => $mg->updateFolderMetadata(
                        (int)$state['folder_a'],
                        $uid,
                        'Committed name',
                        'after rollback',
                        FolderVisibilities::Public
                    ),
                    'operation' => 'updateFolderMetadata',
                ],
            default => null,
        };

        if (!is_array($patch)) {
            exit(2);
        }

        $outcome = concurrency_patch_outcome($outcome, $patch);

    } catch (Throwable $exception) {
        if ($worker === 0 && in_array($scenario, ['C08', 'C09'], true)) {
            $outcome['target_uid'] = (int)($outcome['target_uid'] ?? ($state['race_uid'] ?? $state['uid'] ?? 0));
            $outcome['gallery_id'] = (int)($state['gallery'] ?? 0);
        }

        concurrency_attach_exception($outcome, $exception, $db);
        $emitOutcome($outcome, $statePath, $worker);
        exit(1);
    }

    $emitOutcome($outcome, $statePath, $worker);
    exit(0);
}

if ($command === 'concurrency-set-race') {
    $order = $argv[2] ?? 'concurrent';
    $statePath = $argv[3] ?? '';

    if (!in_array($order, ['concurrent', 'delete_first', 'folder_first', 'overlap_delete_active', 'overlap_folder_active', 'contention_config_lock'], true)) {
        fwrite(STDERR, "unsupported race order\n");
        exit(2);
    }

    $state = concurrency_read_state($statePath);
    $state['race_order'] = $order;
    concurrency_write_state($statePath, $state);
    $phase = (string)($state['phase'] ?? 'a');
    concurrency_race_gate_mutate($statePath, $phase, static function (array &$gate) use ($order): void {
        $gate['race_order'] = $order;
    });
    echo json_encode(['ok' => true, 'race_order' => $order], JSON_UNESCAPED_SLASHES) . "\n";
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
    // C07 deletes the gallery showcase before verify; do not bootstrap Showcase for it.
    $mg = $scenario === 'C07' ? null : $manager('gallery');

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
        $repo = $mg->foldersRepository();
        $folderRows = [];

        foreach ($repo->queryFolders(
            ["showcase_id='{$gallery}'", "user_id='{$uid}'", "name LIKE 'Append %'"],
            'folder_id, display_order, name',
            ['order_by' => 'display_order', 'order_dir' => 'ASC']
        ) as $row) {
            $folderRows[] = $row;
        }

        $orders = array_map(static fn(array $row): int => (int)$row['display_order'], $folderRows);
        $fail('C04-A production folder list count', count($folderRows) === 2);
        $fail('C04-A distinct folder display_order', count($orders) === count(array_unique($orders)) && $orders[0] < $orders[1]);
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
        $fail('phase a uid existed before race', !empty($state['phase_a_uid_present_at_setup']));
        $fail('phase a delete succeeded', (bool)$phaseA[0]['ok']);
        $phaseAUserRow = (int)$db->fetch_field(
            $db->simple_select('users', 'COUNT(uid) AS c', "uid='{$phaseAUid}'"),
            'c'
        );
        $fail('phase a original uid absent after delete', $phaseAUserRow === 0);
        $owned = (int)$db->fetch_field(
            $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "user_id='{$phaseAUid}'"),
            'c'
        );
        $fail('phase a no folders for deleted uid', $owned === 0);
        $phaseADangling = concurrency_count_dangling_folder_memberships($db, $phaseAUid);
        $fail('phase a no dangling folder memberships', $phaseADangling === 0);
        $fail('phase a competing create does not survive', !(bool)$phaseA[1]['ok'] || $owned === 0);
        if (($state['race_order'] ?? '') === 'contention_config_lock') {
            $gate = concurrency_race_gate_load($statePath, 'a');
            $fail('contention phase a config lock held', !empty($gate['config_lock_held']));
            $fail('contention phase a competitor dispatched under lock', !empty($gate['competitor_dispatched']));
        }
        echo json_encode(['scenario' => $scenario, 'phase' => 'a', 'ok' => $ok, 'checks' => $checks, 'workers' => $phaseA], JSON_UNESCAPED_SLASHES) . "\n";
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

    if (($state['race_order'] ?? '') === 'contention_config_lock' && in_array($scenario, ['C08', 'C09'], true)) {
        $gatePhase = $verifyPhase === 'full' ? (string)($state['phase'] ?? 'a') : $verifyPhase;
        $gate = concurrency_race_gate_load($statePath, $gatePhase);
        $fail('contention transaction acquired on folder connection', !empty($gate['transaction_acquired']));
        $fail('contention showcase config lock recorded', !empty($gate['config_lock_held']));
        $fail('folder settings readable after config lock', !empty($gate['settings_read_after_config_lock']));
        $fail('competitor delete dispatched while lock held', !empty($gate['competitor_dispatched']));
        $fail('lock hold released before folder operation finished', !empty($gate['lock_hold_release']));
    }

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
                $repo = $mg->foldersRepository();
                $folderRows = [];

                foreach ($repo->queryFolders(
                    ["showcase_id='{$gallery}'", "user_id='{$uid}'", "name LIKE 'Append %'"],
                    'folder_id, display_order',
                    ['order_by' => 'display_order', 'order_dir' => 'ASC']
                ) as $row) {
                    $folderRows[] = $row;
                }

                $orders = array_map(static fn(array $row): int => (int)$row['display_order'], $folderRows);
                $fail('C04-A production folder list count', count($folderRows) === 2);
                $fail('C04-A distinct folder display_order', count($orders) === 2 && $orders[0] < $orders[1]);
            }

            $fail('C04-B worker0 membership append', (bool)$w0['ok']);
            $fail('C04-B worker1 membership append', (bool)$w1['ok']);
            $memberships = array_values($mg->listMembershipsOrdered((int)$state['folder_id']));
            $fail('C04-B two memberships', count($memberships) === 2);
            $memOrders = array_column($memberships, 'display_order');
            $entryIds = array_map(static fn(array $row): int => (int)$row['entry_id'], $memberships);
            $fail('C04-B distinct membership display_order', count($memOrders) === count(array_unique($memOrders)) && $memOrders[0] < $memOrders[1]);
            $fail('C04-B entry_a associated', in_array((int)$state['entry_a'], $entryIds, true));
            $fail('C04-B entry_b associated', in_array((int)$state['entry_b'], $entryIds, true));
        })(),
        'C05' => (static function () use ($db, $gallery, $state, $w0, $w1, $fail): void {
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
            $entryRow = $db->fetch_field(
                $db->simple_select("myshowcase_data{$gallery}", 'entry_id', "entry_id='{$state['entry_id']}'"),
                'entry_id'
            );
            $fail('underlying entry preserved', !empty($entryRow));
        })(),
        'C06' => (static function () use ($db, $gallery, $blog, $state, $w0, $w1, $fail): void {
            $sharedId = 42_001;
            $fail('c06 setup had no gallery race membership', (int)($state['c06_gallery_membership_before'] ?? -1) === 0);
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
            $orphanByEntry = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "entry_id='{$preEntry}'"),
                'c'
            );
            $fail('predelete entry has no orphan memberships globally', $orphanByEntry === 0);
            $fail('data table dropped', !showcaseDataTableExists($gallery));
        })(),
        'C08' => (static function () use ($db, $state, $w0, $w1, $fail): void {
            $phaseAUid = (int)($state['phase_a_uid'] ?? 0);
            $phaseA = $state['phase_a_workers'] ?? null;

            if (is_array($phaseA) && isset($phaseA[0], $phaseA[1])) {
                $fail('phase a uid existed before race', !empty($state['phase_a_uid_present_at_setup']));
                $fail('phase a delete succeeded', (bool)$phaseA[0]['ok']);
                $fail('phase a original uid absent', (int)$db->fetch_field(
                    $db->simple_select('users', 'COUNT(uid) AS c', "uid='{$phaseAUid}'"),
                    'c'
                ) === 0);
                $phaseAOwned = (int)$db->fetch_field(
                    $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "user_id='{$phaseAUid}'"),
                    'c'
                );
                $fail('phase a no folders for deleted uid', $phaseAOwned === 0);
                $fail('phase a competing create does not survive delete', !(bool)$phaseA[1]['ok'] || $phaseAOwned === 0);
            }

            $phaseBUid = (int)($state['phase_b_uid'] ?? $state['uid'] ?? 0);
            $fail('phase a uid absent before phase b completion', (int)$db->fetch_field(
                $db->simple_select('users', 'COUNT(uid) AS c', "uid='{$phaseAUid}'"),
                'c'
            ) === 0);
            $fail('phase b account identity distinct from phase a', ($state['phase_b_username'] ?? '') === 'conc_member_b');
            $fail('phase b uid existed before race', !empty($state['phase_b_uid_present_at_setup']));
            $fail('phase b account delete succeeded', (bool)$w0['ok']);
            $fail('phase b deleted uid absent by uid', (int)$db->fetch_field(
                $db->simple_select('users', 'COUNT(uid) AS c', "uid='{$phaseBUid}'"),
                'c'
            ) === 0);
            $owned = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "user_id='{$phaseBUid}'"),
                'c'
            );
            $fail('no folders for phase b deleted user', $owned === 0);
            $phaseBDangling = concurrency_count_dangling_folder_memberships($db, $phaseBUid);
            $fail('phase b no dangling folder memberships', $phaseBDangling === 0);
            $fail('phase b competing create does not survive delete', !(bool)$w1['ok'] || $owned === 0);
        })(),
        'C09' => (static function () use ($db, $state, $w0, $w1, $fail): void {
            $gallery = (int)($state['gallery'] ?? 0);
            $raceUid = (int)($state['race_uid'] ?? $state['uid'] ?? 0);
            $fail('account delete succeeded', (bool)$w0['ok']);
            $fail('deleted uid absent by uid', (int)$db->fetch_field(
                $db->simple_select('users', 'COUNT(uid) AS c', "uid='{$raceUid}'"),
                'c'
            ) === 0);
            $folders = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "showcase_id='{$gallery}' AND user_id='{$raceUid}'"),
                'c'
            );
            $fail('owned gallery folders removed', $folders === 0);
            $danglingGallery = (int)$db->fetch_field(
                $db->simple_select(
                    'myshowcase_folder_entries fe LEFT JOIN ' . $db->table_prefix . 'myshowcase_folders f ON f.folder_id=fe.folder_id',
                    'COUNT(fe.folder_entry_id) AS c',
                    "f.folder_id IS NULL OR (f.showcase_id='{$gallery}' AND f.user_id='{$raceUid}')"
                ),
                'c'
            );
            $fail('no dangling gallery memberships', $danglingGallery === 0);
            $fail('competing membership does not survive delete', !(bool)$w1['ok'] || $danglingGallery === 0);
            $controlUid = (int)($state['control_uid'] ?? 0);
            $controlFolders = (int)$db->fetch_field(
                $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "user_id='{$controlUid}'"),
                'c'
            );
            $fail('control account still exists', (int)$db->fetch_field(
                $db->simple_select('users', 'COUNT(uid) AS c', "uid='{$controlUid}'"),
                'c'
            ) === 1);
            $fail('control folder preserved', $controlFolders === 1);
            $controlEntryRow = (int)$db->fetch_field(
                $db->simple_select("myshowcase_data{$gallery}", 'COUNT(entry_id) AS c', "entry_id='{$state['control_entry_id']}'"),
                'c'
            );
            $fail('control showcase entry row preserved', $controlEntryRow === 1);
            $controlMem = (int)$db->fetch_field(
                $db->simple_select(
                    'myshowcase_folder_entries',
                    'COUNT(folder_entry_id) AS c',
                    "folder_id='{$state['control_folder_id']}' AND entry_id='{$state['control_entry_id']}'"
                ),
                'c'
            );
            $fail('control membership preserved', $controlMem === 1);
        })(),
        'C10' => (static function () use ($db, $gallery, $state, $uid, $w0, $w1, $fail, $mg): void {
            $fail('worker0 transaction rollback completed', (bool)$w0['ok']);
            $fail('worker0 staged changed value before rollback', ($w0['staged_folder_b_name'] ?? '') === 'Txn rollback probe');
            $fail('worker0 original folder_b name recorded', ($w0['original_folder_b_name'] ?? '') === 'Rollback B');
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
            $finalBName = (string)$db->fetch_field($db->simple_select('myshowcase_folders', 'name', "folder_id='{$state['folder_b']}'"), 'name');
            $fail('folder_b subsequent mutation persisted', $finalBName === 'Rollback B final');
        })(),
        default => exit(2),
    };

    $payload = [
        'scenario' => $scenario,
        'phase' => $verifyPhase === 'full' ? 'full' : $verifyPhase,
        'engine' => (string)$db->type,
        'ok' => $ok,
        'workers' => [$w0, $w1],
        'checks' => $checks,
    ];

    if (str_contains(strtolower((string)$db->type), 'mysql')) {
        $isolation = (string)$db->fetch_field($db->write_query('SELECT @@transaction_isolation AS v'), 'v');
        $payload['mysql_transaction_isolation'] = $isolation;
    }

    echo json_encode($payload, JSON_UNESCAPED_SLASHES) . "\n";
    exit($ok ? 0 : 1);
}

if ($command === 'concurrency-db-snapshot') {
    $scenario = strtoupper($argv[2] ?? '');
    $statePath = $argv[3] ?? '';
    $state = concurrency_read_state($statePath);
    global $db;

    $uid = match ($scenario) {
        'C08' => (int)($state['phase_b_uid'] ?? $state['uid'] ?? 0),
        'C09' => (int)($state['race_uid'] ?? $state['uid'] ?? 0),
        default => (int)($state['uid'] ?? 0),
    };
    $gallery = (int)($state['gallery'] ?? 0);
    $inProcess = concurrency_contention_db_snapshot($db, $uid, $gallery);
    $independent = [];

    if (str_contains(strtolower((string)$db->type), 'sqlite')) {
        $independent = concurrency_sqlite_independent_snapshot((string)(getcwd() ?: '.'), $db->table_prefix, $uid, $gallery);
    }

    echo json_encode(
        ['ok' => true, 'scenario' => $scenario, 'uid' => $uid, 'in_process' => $inProcess, 'independent' => $independent],
        JSON_UNESCAPED_SLASHES
    ) . "\n";
    exit(0);
}