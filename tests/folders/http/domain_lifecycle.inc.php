<?php

declare(strict_types=1);

use MyShowcase\Enum\FolderVisibilities;
use MyShowcase\Util\BuildShowcase;

use function MyShowcase\Plugin\Functions\showcaseDelete;

use const MyShowcase\Plugin\Core\REGISTERED_GROUP_ID;

$lifeEntry = $insertEntry($gallery, $memberUid, 0, 'life-entry');
$lifeFolder = (int)$mg->createFolder($memberUid, 'Life folder');
$check($mg->addEntryToFolder($lifeFolder, $lifeEntry), 'lifecycle membership added');
$check(
    (int)$db->fetch_field($db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "folder_id='{$lifeFolder}' AND entry_id='{$lifeEntry}'"), 'c') === 1,
    'lifecycle membership exists before delete'
);
$check((new BuildShowcase())->getShowcase($gallery)->context->entries_manager->deleteEntry($lifeEntry) !== false, 'lifecycle entry delete');
$check(
    (int)$db->fetch_field($db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "folder_id='{$lifeFolder}' AND entry_id='{$lifeEntry}'"), 'c') === 0,
    'lifecycle entry delete removes memberships'
);
$attachCount = (int)$db->fetch_field($db->simple_select("myshowcase_data{$gallery}", 'COUNT(entry_id) AS c'), 'c');
$check($attachCount > 0, 'folder delete preserves other entries');

$delFolderEntry = $insertEntry($gallery, $memberUid, 0, substr(md5('del-folder-entry'), 0, 10));
$delFolderId = (int)$mg->createFolder($memberUid, 'Delete me');
$check($mg->addEntryToFolder($delFolderId, $delFolderEntry), 'membership before folder delete');
$check($mg->deleteFolder($delFolderId, $memberUid), 'folder delete');
$check(
    (int)$db->fetch_field($db->simple_select("myshowcase_data{$gallery}", 'COUNT(entry_id) AS c', "entry_id='{$delFolderEntry}'"), 'c') === 1,
    'folder delete preserves entry row'
);

$delUserFolder = (int)$mg->createFolder($memberUid, 'User del');
require_once MYBB_ROOT . 'inc/datahandlers/user.php';
$password = bin2hex(random_bytes(8));
$handler = new UserDataHandler('insert');
$handler->set_data([
    'username' => 'folder_del_user', 'password' => $password, 'password2' => $password,
    'email' => 'folderdel@example.localhost', 'email2' => 'folderdel@example.localhost',
    'usergroup' => REGISTERED_GROUP_ID, 'regip' => '127.0.0.1',
]);
if ($handler->validate_user()) {
    $handler->insert_user();
}
$delUid = (int)$db->fetch_field($db->simple_select('users', 'uid', "username='folder_del_user'"), 'uid');
$delShowcase = (int)$mg->createFolder($delUid, 'Owned by delete user');
$delHandler = new UserDataHandler('delete');
$check((bool)$delHandler->delete_user([$delUid], 1), 'account delete integration');
$check(
    (int)$db->fetch_field($db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "user_id='{$delUid}'"), 'c') === 0,
    'account delete removes owned folders'
);

$emptyShowcaseFolder = (int)$mg->createFolder($memberUid, 'Pre showcase delete');
$blogSid = $showcaseId('blog');
$db->delete_query('myshowcase_folder_entries', "folder_id IN (SELECT folder_id FROM {$db->table_prefix}myshowcase_folders WHERE showcase_id='{$blogSid}')");
$db->delete_query('myshowcase_folders', "showcase_id='{$blogSid}'");
$db->insert_query('myshowcase_folders', [
    'public_id' => substr(md5('orphan-blog'), 0, 10),
    'showcase_id' => $blogSid,
    'user_id' => $memberUid,
    'name' => 'Blog only folder',
    'description' => '',
    'visibility' => FolderVisibilities::Public,
    'password' => '',
    'display_order' => 0,
    'dateline' => $when(),
    'update_dateline' => $when(),
]);
showcaseDelete($blogSid);
$check(
    (int)$db->fetch_field($db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "showcase_id='{$blogSid}'"), 'c') === 0,
    'showcase delete removes folders'
);