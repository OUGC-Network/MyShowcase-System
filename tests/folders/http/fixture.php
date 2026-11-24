<?php

declare(strict_types=1);

/**
 * Board-side folder domain checks for tests/folders/http/board.py. Run from the board root; no public routes.
 *
 *   php tests/folders/http/fixture.php run-checks
 */

define('IN_MYBB', 1);
define('IN_ADMINCP', 1);
define('NO_ONLINE', 1);

$_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
$_SERVER['QUERY_STRING'] ??= '';

require './inc/init.php';

use MyShowcase\Enum\FolderVisibilities;
use MyShowcase\Repository\PermissionsRepository;
use MyShowcase\Service\FoldersManager;
use MyShowcase\Util\BuildShowcase;

use const MyShowcase\Plugin\Core\GUEST_GROUP_ID;
use const MyShowcase\Plugin\Core\REGISTERED_GROUP_ID;
use const MyShowcase\Plugin\Core\TABLES_DATA;

global $db, $cache;

$command = $argv[1] ?? '';
$passes = 0;
$failures = [];

$check = static function (bool $condition, string $name) use (&$passes, &$failures): void {
    if ($condition) {
        ++$passes;
    } else {
        $failures[] = $name;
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

    if ($entry_id > 0) {
        $row['entry_id'] = $entry_id;
    }

    return (int)$db->insert_query("myshowcase_data{$sid}", $row);
};

$manager = static function (string $route) use ($showcaseId): FoldersManager {
    return (new BuildShowcase())->getShowcase($showcaseId($route))->context->folders_manager;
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

        $folderA = (int)$mg->createFolder($memberUid, 'Album A', 'desc', FolderVisibilities::Public);
        $check($folderA > 0, 'create folder in gallery');

        $sharedEntry = 4242;
        $insertEntry($gallery, $memberUid, $sharedEntry, 'g' . substr(md5('g'), 0, 8), true);
        $insertEntry($blog, $memberUid, $sharedEntry, 'b' . substr(md5('b'), 0, 8), false);

        $check($mg->addEntryToFolder($folderA, $sharedEntry), 'gallery membership');
        $folderB = (int)$mb->createFolder($memberUid, 'Blog folder');
        $check($folderB > 0 && $mb->addEntryToFolder($folderB, $sharedEntry), 'blog membership same entry id');

        (new BuildShowcase())->getShowcase($gallery)->context->entries_manager->deleteEntry($sharedEntry);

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

        $entryForMem = $insertEntry($gallery, $memberUid);
        $check($mg->addEntryToFolder($folderA, $entryForMem), 'add membership');
        $rows = $mg->listMembershipsOrdered($folderA);
        $feIds = array_keys($rows);
        $check(count($feIds) >= 1, 'list memberships ordered');

        if (count($feIds) >= 2) {
            $reversed = array_reverse($feIds);
            $check($mg->reorderMemberships($folderA, $reversed), 'reorder memberships');
        }

        $wrongShowcase = $blog;
        $check(!$mg->removeEntryFromFolder($folderB, $entryForMem), 'remove from foreign showcase folder refused');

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
        $check(!$mg->createFolder($memberUid, '', 'x'), 'refuse empty folder name');

        print(json_encode(['passes' => $passes, 'failures' => $failures], JSON_UNESCAPED_SLASHES) . "\n");
        exit($failures === [] ? 0 : 1);

    default:
        fwrite(STDERR, "unknown command\n");
        exit(2);
}