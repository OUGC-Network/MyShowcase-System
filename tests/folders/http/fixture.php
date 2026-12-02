<?php

declare(strict_types=1);

/**
 * Board-side folder domain checks for tests/folders/http/board.py. Run from the board root; no public routes.
 *
 *   php tests/folders/http/fixture.php run-checks
 */

use MyShowcase\Enum\CacheDataTypes;
use MyShowcase\Enum\FolderVisibilities;
use MyShowcase\Service\CacheManager;
use MyShowcase\Repository\FoldersRepository;
use MyShowcase\Repository\PermissionsRepository;
use MyShowcase\Service\FoldersManager;
use MyShowcase\Service\SchemaManager;
use MyShowcase\Util\BuildShowcase;

use function MyShowcase\Plugin\Functions\showcaseDelete;

use const MyShowcase\Plugin\Core\GUEST_GROUP_ID;
use const MyShowcase\Plugin\Core\REGISTERED_GROUP_ID;
use const MyShowcase\Plugin\Core\TABLES_DATA;

define('IN_MYBB', 1);
define('IN_ADMINCP', 1);
define('NO_ONLINE', 1);

$_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
$_SERVER['QUERY_STRING'] ??= '';

$command = $argv[1] ?? '';
$concBootstrap = in_array($command, [
    'concurrency-setup',
    'concurrency-setup-b',
    'concurrency-run',
    'concurrency-verify',
    'concurrency-set-race',
    'concurrency-db-snapshot',
], true);

if ($concBootstrap) {
    require __DIR__ . '/concurrency_sync.inc.php';
    concurrency_bootstrap_enter(getcwd() ?: '.');
}

require './inc/init.php';

global $db, $cache;

$cacheManager = new CacheManager($db, $cache);
foreach ([CacheDataTypes::Config, CacheDataTypes::Permissions, CacheDataTypes::Fields] as $cacheType) {
    $cacheManager->update($cacheType);
}

if ($concBootstrap) {
    concurrency_bootstrap_exit();

    if (isset($db)) {
        concurrency_configure_sqlite_connection($db);
    }
}

$passes = 0;
$failures = [];

$check = static function (bool $condition, string $name) use (&$passes, &$failures): void {
    if ($condition) {
        ++$passes;
        echo "PASS {$name}\n";
    } else {
        $failures[] = $name;
        echo "FAIL {$name}\n";
    }
};

$when = static fn(): string => str_contains((string)$db->type, 'sqlite') ? (string)TIME_NOW : gmdate('Y-m-d H:i:s', TIME_NOW);

$showcaseId = static function (string $route) use ($db): int {
    return (int)$db->fetch_field(
        $db->simple_select('myshowcase_config', 'showcase_id', "route_identifier='" . $db->escape_string($route) . "'"),
        'showcase_id'
    );
};

$insertEntry = static function (int $sid, int $uid, int $entry_id = 0, string $public = '', bool $gallery = false) use ($db, $when): int {
    $public = $public !== '' ? $public : substr(md5((string)microtime(true)), 0, 10);
    $now = $when();
    $row = [
        'public_id' => $public,
        'entry_slug_custom' => 'folder-test',
        'post_hash' => $public,
        'user_id' => $uid,
        'username' => 'u' . $uid,
        'subject' => 'Folder test entry',
        'message' => 'x',
        'dateline' => $now,
        'update_dateline' => $now,
        'status' => 1,
        'is_closed' => 0,
        'is_sticky' => 0,
        'views' => 0,
    ];

    if ($gallery) {
        $row += ['title' => 'Folder test entry', 'image' => '', 'caption' => '', 'category' => 1];
    }

    $query = $db->simple_select(
        'myshowcase_fields',
        'field_key, field_type',
        "collection_id=(SELECT collection_id FROM {$db->table_prefix}myshowcase_config WHERE showcase_id='{$sid}')"
    );

    while ($field = $db->fetch_array($query)) {
        if (!isset($row[$field['field_key']])) {
            $row[$field['field_key']] = preg_match('/int/i', (string)$field['field_type']) ? 0 : '';
        }
    }

    $table = "myshowcase_data{$sid}";
    $explicitId = $entry_id > 0;

    if ($explicitId) {
        $row['entry_id'] = $entry_id;
    }

    $inserted = $db->insert_query($table, $row, !$explicitId);

    if ($explicitId) {
        if ($inserted === false) {
            throw new RuntimeException("Explicit entry insert failed for showcase {$sid}");
        }

        $verified = (int)$db->fetch_field(
            $db->simple_select(
                $table,
                'entry_id',
                "entry_id='{$entry_id}' AND public_id='" . $db->escape_string($public) . "'",
                ['limit' => 1]
            ),
            'entry_id'
        );

        if ($verified !== $entry_id) {
            throw new RuntimeException("Explicit entry {$entry_id} not found after insert on showcase {$sid}");
        }

        return $entry_id;
    }

    return (int)$inserted;
};

$manager = static function (string $route) use ($showcaseId): FoldersManager {
    $id = $showcaseId($route);

    return (new BuildShowcase())->getShowcase($id, $route)->folders_manager;
};

switch ($command) {
    case 'run-checks':
        $gallery = $showcaseId('gallery');
        $blog = $showcaseId('blog');
        $check($gallery > 0 && $blog > 0, 'showcases exist');

        $memberUid = (int)$db->fetch_field($db->simple_select('users', 'uid', "username='member1'", ['limit' => 1]), 'uid');

        if (!$memberUid) {
            require_once MYBB_ROOT . 'inc/datahandlers/user.php';
            $password = bin2hex(random_bytes(10));
            $handler = new UserDataHandler('insert');
            $handler->set_data([
                'username' => 'member1', 'password' => $password, 'password2' => $password,
                'email' => 'member1@example.localhost', 'email2' => 'member1@example.localhost',
                'usergroup' => REGISTERED_GROUP_ID, 'regip' => '127.0.0.1',
            ]);
            $handler->validate_user() && $handler->insert_user();
            $memberUid = (int)$db->fetch_field($db->simple_select('users', 'uid', "username='member1'"), 'uid');
        }

        $mg = $manager('gallery');
        $mb = $manager('blog');

        require __DIR__ . '/transaction_ownership.inc.php';

        $folderA = (int)$mg->createFolder($memberUid, 'Album A', 'desc', FolderVisibilities::Public);
        $check($folderA > 0, 'create folder in gallery');

        $sharedEntry = 4242;
        $insertEntry($gallery, $memberUid, $sharedEntry, 'g' . substr(md5('g'), 0, 8), true);
        $insertEntry($blog, $memberUid, $sharedEntry, 'b' . substr(md5('b'), 0, 8), false);

        $check($mg->addEntryToFolder($folderA, $sharedEntry), 'gallery membership');
        $folderB = (int)$mb->createFolder($memberUid, 'Blog folder');
        $check($folderB > 0 && $mb->addEntryToFolder($folderB, $sharedEntry), 'blog membership same entry id');

        (new BuildShowcase())->getShowcase($gallery, 'gallery')->entries_manager->deleteEntry($sharedEntry);

        $gCount = (int)$db->fetch_field(
            $db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "folder_id='{$folderA}' AND entry_id='{$sharedEntry}'"),
            'c'
        );
        $bCount = (int)$db->fetch_field(
            $db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "folder_id='{$folderB}' AND entry_id='{$sharedEntry}'"),
            'c'
        );
        $check($gCount === 0 && $bCount === 1, 'scoped entry delete keeps other showcase');

        $f1 = (int)$mg->createFolder($memberUid, 'One');
        $f2 = (int)$mg->createFolder($memberUid, 'Two');
        $check($mg->reorderFolders([$f2, $f1], $memberUid), 'valid folder reorder');
        $order = array_column(iterator_to_array($mg->foldersRepository()->queryFolders(
            ["showcase_id='{$gallery}'", "user_id='{$memberUid}'", "folder_id IN ('{$f1}','{$f2}')"],
            'folder_id, display_order'
        )), 'display_order', 'folder_id');
        $check((int)($order[$f2] ?? -1) === 0 && (int)($order[$f1] ?? -1) === 1, 'folder order applied');

        $beforeFail = (int)$db->fetch_field(
            $db->simple_select('myshowcase_folders', 'display_order', "folder_id='{$f1}'"),
            'display_order'
        );
        $check(!$mg->reorderFolders([$f1, 999999], $memberUid), 'invalid folder reorder refused');
        $afterFail = (int)$db->fetch_field(
            $db->simple_select('myshowcase_folders', 'display_order', "folder_id='{$f1}'"),
            'display_order'
        );
        $check($beforeFail === $afterFail, 'folder reorder rollback');

        $check(!$mg->reorderFolders([$f1, $f1], $memberUid), 'duplicate folder ids refused');

        $entryForMemA = $insertEntry($gallery, $memberUid, 0, 'mem-a');
        $entryForMemB = $insertEntry($gallery, $memberUid, 0, 'mem-b');
        $check($mg->addEntryToFolder($folderA, $entryForMemA) && $mg->addEntryToFolder($folderA, $entryForMemB), 'two memberships in gallery folder');
        $rows = $mg->listMembershipsOrdered($folderA);
        $feIds = array_keys($rows);
        $check(count($feIds) === 2, 'two memberships listed in order');
        $reversed = array_reverse($feIds);
        $check($mg->reorderMemberships($folderA, $reversed), 'reorder memberships');
        $rowsAfter = $mg->listMembershipsOrdered($folderA);
        $afterOrder = array_column($rowsAfter, 'display_order', 'folder_entry_id');
        $check((int)($afterOrder[$reversed[0]] ?? -1) === 0 && (int)($afterOrder[$reversed[1]] ?? -1) === 1, 'membership display_order stored');
        $beforeBadMem = (int)$db->fetch_field(
            $db->simple_select('myshowcase_folder_entries', 'display_order', "folder_entry_id='{$feIds[0]}'"),
            'display_order'
        );
        $check(!$mg->reorderMemberships($folderA, [$feIds[0], 999999]), 'invalid membership id refused');
        $check($beforeBadMem === (int)$db->fetch_field(
            $db->simple_select('myshowcase_folder_entries', 'display_order', "folder_entry_id='{$feIds[0]}'"),
            'display_order'
        ), 'membership reorder rollback');
        $check(!$mg->reorderMemberships($folderA, [$feIds[0], $feIds[0]]), 'duplicate membership ids refused');

        $blogEntry = $insertEntry($blog, $memberUid, 0, 'blog-only');
        $check($mb->addEntryToFolder($folderB, $blogEntry), 'blog membership for foreign removal');
        $blogMemBefore = (int)$db->fetch_field(
            $db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "folder_id='{$folderB}' AND entry_id='{$blogEntry}'"),
            'c'
        );
        $check($blogMemBefore === 1, 'blog membership exists before cross-showcase removal');
        $check(!$mg->removeEntryFromFolder($folderB, $blogEntry), 'remove from foreign showcase folder refused');
        $check($blogMemBefore === (int)$db->fetch_field(
            $db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "folder_id='{$folderB}' AND entry_id='{$blogEntry}'"),
            'c'
        ), 'blog membership preserved after foreign removal attempt');

        $guest = array_merge(PermissionsRepository::defaultValues(), PermissionsRepository::globalGroupOverrides(GUEST_GROUP_ID));
        $check(
            (int)($guest['folders_can_create'] ?? -1) === 0
            && (int)($guest['folders_can_add_others_entries'] ?? -1) === 0
            && (int)($guest['folders_can_set_password'] ?? -1) === 0,
            'guest folder permission defaults'
        );

        $member = array_merge(PermissionsRepository::defaultValues(), PermissionsRepository::globalGroupOverrides(REGISTERED_GROUP_ID));
        $memberRow = $db->fetch_array(
            $db->simple_select(
                'myshowcase_permissions',
                'folders_can_create, folders_can_add_others_entries, folders_can_set_password',
                "showcase_id='0' AND group_id='" . REGISTERED_GROUP_ID . "'",
                ['limit' => 1]
            )
        ) ?: [];
        $check(
            (int)($member['folders_can_create'] ?? -1) === 1
            && (int)($member['folders_can_add_others_entries'] ?? -1) === 0
            && (int)($member['folders_can_set_password'] ?? -1) === 1
            && (int)($memberRow['folders_can_create'] ?? -1) === 1
            && (int)($memberRow['folders_can_set_password'] ?? -1) === 1,
            'registered folder permission overrides'
        );

        foreach (['myshowcase_folders', 'myshowcase_folder_entries'] as $table) {
            $check($db->table_exists($table), "table {$table} exists");
        }

        $check(!$mg->createFolder(0, 'No owner'), 'refuse owner zero');
        $check(!$mg->createFolder(999999, 'Ghost owner'), 'refuse nonexistent owner');
        $check(!$mg->createFolder($memberUid, '', 'x'), 'refuse empty folder name');
        $check(!$mg->createFolder($memberUid, str_repeat('n', 121)), 'refuse long folder name');
        $check(!FolderVisibilities::isValid(99) && !$mg->createFolder($memberUid, 'bad-vis', '', 99), 'refuse invalid visibility');
        $publicA = $db->fetch_field($db->simple_select('myshowcase_folders', 'public_id', "folder_id='{$folderA}'"), 'public_id');
        $check($mg->updateFolderMetadata($folderA, $memberUid, 'Renamed', 'new', FolderVisibilities::Members), 'metadata update');
        $check($publicA === $db->fetch_field($db->simple_select('myshowcase_folders', 'public_id', "folder_id='{$folderA}'"), 'public_id'), 'rename preserves public_id');
        $limitFolder = (int)$mg->createFolder($memberUid, 'Limit probe');
        $db->update_query('myshowcase_config', ['folders_max_per_user' => 1], "showcase_id='{$gallery}'");
        $check(!$mg->createFolder($memberUid, 'Over limit'), 'folder limit enforced');
        $db->update_query('myshowcase_config', ['folders_max_per_user' => 0], "showcase_id='{$gallery}'");

        $db->update_query('myshowcase_config', ['folders_multiple_membership' => 0], "showcase_id='{$gallery}'");
        $singleFolder = (int)$mg->createFolder($memberUid, 'Single mem');
        $singleEntry = $insertEntry($gallery, $memberUid, 0, 'single-mem');
        $check($mg->addEntryToFolder($singleFolder, $singleEntry), 'single membership allowed');
        $check(!$mg->addEntryToFolder($folderA, $singleEntry), 'second folder membership refused when disabled');
        $db->update_query('myshowcase_config', ['folders_multiple_membership' => 1], "showcase_id='{$gallery}'");

        require __DIR__ . '/domain_restrictions.inc.php';
        require __DIR__ . '/domain_integration.inc.php';
        require __DIR__ . '/domain_integrity.inc.php';
        require __DIR__ . '/domain_lifecycle.inc.php';

        print(json_encode(['passes' => $passes, 'failures' => $failures], JSON_UNESCAPED_SLASHES) . "\n");
        exit($failures === [] ? 0 : 1);

    case 'concurrency-prepare-sqlite':
        require_once __DIR__ . '/concurrency_sync.inc.php';

        if (isset($db)) {
            concurrency_configure_sqlite_connection($db);
            $status = concurrency_probe_sqlite_database_file(getcwd() ?: '.');
            echo json_encode(['ok' => true, 'sqlite' => $status], JSON_UNESCAPED_SLASHES) . "\n";
            exit(0);
        }
        fwrite(STDERR, "database not initialized\n");
        exit(2);

    case 'transaction-ownership':
        $gallery = $showcaseId('gallery');

        if ($gallery <= 0) {
            fwrite(STDERR, "transaction-ownership requires gallery showcase\n");
            exit(2);
        }

        $memberUid = (int)$db->fetch_field($db->simple_select('users', 'uid', "username='member1'", ['limit' => 1]), 'uid');

        if ($memberUid <= 0) {
            require_once MYBB_ROOT . 'inc/datahandlers/user.php';
            $password = bin2hex(random_bytes(10));
            $handler = new UserDataHandler('insert');
            $handler->set_data([
                'username' => 'member1', 'password' => $password, 'password2' => $password,
                'email' => 'member1@example.localhost', 'email2' => 'member1@example.localhost',
                'usergroup' => REGISTERED_GROUP_ID, 'regip' => '127.0.0.1',
            ]);
            $handler->validate_user() && $handler->insert_user();
            $memberUid = (int)$db->fetch_field($db->simple_select('users', 'uid', "username='member1'"), 'uid');
        }

        $mg = $manager('gallery');
        require __DIR__ . '/transaction_ownership.inc.php';
        print(json_encode(['passes' => $passes, 'failures' => $failures], JSON_UNESCAPED_SLASHES) . "\n");
        exit($failures === [] ? 0 : 1);

    case 'concurrency-setup':
    case 'concurrency-setup-b':
    case 'concurrency-run':
    case 'concurrency-verify':
    case 'concurrency-set-race':
    case 'concurrency-db-snapshot':
        require __DIR__ . '/concurrency_handlers.php';
        break;

    default:
        fwrite(STDERR, "unknown command\n");
        exit(2);
}