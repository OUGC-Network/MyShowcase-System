<?php

declare(strict_types=1);

use MyShowcase\Enum\ContentStatuses;
use MyShowcase\Enum\FolderVisibilities;
use MyShowcase\Util\BuildShowcase;

use function MyShowcase\Plugin\Functions\showcaseDelete;

use const MyShowcase\Plugin\Core\REGISTERED_GROUP_ID;

$softEntry = $insertEntry($gallery, $memberUid, 0, 'soft-entry');
$softFolder = (int)$mg->createFolder($memberUid, 'Soft folder');
$check($mg->addEntryToFolder($softFolder, $softEntry), 'soft-delete membership added');
$softCtx = (new BuildShowcase())->getShowcase($gallery)->context;
$softRow = $db->fetch_array($db->simple_select("myshowcase_data{$gallery}", '*', "entry_id='{$softEntry}'"));
$softCtx->entries_repository->updateEntry(
    $softCtx->entries_manager->generateEntry(array_merge($softRow, ['status' => ContentStatuses::SoftDeleted]))
);
$check(
    (int)$db->fetch_field($db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "folder_id='{$softFolder}' AND entry_id='{$softEntry}'"), 'c') === 1,
    'soft-deleted entry keeps folder membership'
);
$softCtx->entries_repository->updateEntry(
    $softCtx->entries_manager->generateEntry(array_merge($softRow, ['status' => ContentStatuses::VisibleApproved]))
);
$check(
    (int)$db->fetch_field($db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "folder_id='{$softFolder}' AND entry_id='{$softEntry}'"), 'c') === 1,
    'restored entry keeps single membership'
);
$check(
    (int)$db->fetch_field($db->simple_select("myshowcase_data{$gallery}", 'status', "entry_id='{$softEntry}'"), 'status') === ContentStatuses::VisibleApproved,
    'restored entry is visible'
);

$sharedNumeric = 88001;
$galleryShared = $insertEntry($gallery, $memberUid, $sharedNumeric, substr(md5('g-share'), 0, 10), true);
$blogShared = $insertEntry($blog, $memberUid, $sharedNumeric, substr(md5('b-share'), 0, 10), false);
$gallerySharedFolder = (int)$mg->createFolder($memberUid, 'Gallery share');
$blogSharedFolder = (int)$mb->createFolder($memberUid, 'Blog share');
$check($mg->addEntryToFolder($gallerySharedFolder, $galleryShared), 'gallery membership same numeric id');
$check($mb->addEntryToFolder($blogSharedFolder, $blogShared), 'blog membership same numeric id');
$check((new BuildShowcase())->getShowcase($gallery)->context->entries_manager->deleteEntry($galleryShared) !== false, 'permanent gallery delete');
$check(
    (int)$db->fetch_field($db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "folder_id='{$gallerySharedFolder}' AND entry_id='{$galleryShared}'"), 'c') === 0,
    'gallery permanent delete removes gallery membership'
);
$check(
    (int)$db->fetch_field($db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "folder_id='{$blogSharedFolder}' AND entry_id='{$sharedNumeric}'"), 'c') === 1,
    'blog membership preserved for same numeric id in other showcase'
);

$attachEntry = $insertEntry($gallery, $memberUid, 0, 'attach-entry');
$attachFolder = (int)$mg->createFolder($memberUid, 'Attach folder');
$check($mg->addEntryToFolder($attachFolder, $attachEntry), 'attachment scenario membership');
$attachUploadRoot = MYBB_ROOT . 'uploads/myshowcase-folders-fixture';
if (!is_dir($attachUploadRoot)) {
    mkdir($attachUploadRoot, 0o777, true);
}
$db->update_query('myshowcase_config', ['attachments_uploads_path' => $db->escape_string($attachUploadRoot)], "showcase_id='{$gallery}'");
$attachStored = 'life_' . $attachEntry . '_' . bin2hex(random_bytes(4)) . '.attach';
$attachPng = $attachUploadRoot . '/pixel.png';
file_put_contents($attachPng, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
copy($attachPng, $attachUploadRoot . '/' . $attachStored);
$attachDigestBefore = hash_file('sha256', $attachUploadRoot . '/' . $attachStored);
$attachId = (int)$db->insert_query('myshowcase_attachments', [
    'public_id' => substr(md5($attachStored), 0, 10),
    'showcase_id' => $gallery,
    'entry_id' => $attachEntry,
    'user_id' => $memberUid,
    'post_hash' => '',
    'file_name' => $attachStored,
    'mime_type' => 'image/png',
    'file_size' => filesize($attachUploadRoot . '/' . $attachStored),
    'attachment_name' => 'pixel.png',
    'status' => 1,
    'dateline' => $when(),
    'update_dateline' => $when(),
    'comment_id' => 0,
    'thumbnail_name' => '',
    'field_id' => 0,
]);
$check($mg->deleteFolder($attachFolder, $memberUid), 'folder delete with attachment');
$check(
    (int)$db->fetch_field($db->simple_select('myshowcase_attachments', 'COUNT(attachment_id) AS c', "attachment_id='{$attachId}'"), 'c') === 1,
    'folder delete preserves attachment row'
);
$check(
    (int)$db->fetch_field($db->simple_select("myshowcase_data{$gallery}", 'COUNT(entry_id) AS c', "entry_id='{$attachEntry}'"), 'c') === 1,
    'folder delete preserves entry row with attachment'
);
$check(
    is_file($attachUploadRoot . '/' . $attachStored) && hash_file('sha256', $attachUploadRoot . '/' . $attachStored) === $attachDigestBefore,
    'folder delete preserves attachment file bytes'
);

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

$contentPassword = bin2hex(random_bytes(8));
$contentHandler = new UserDataHandler('insert');
$contentHandler->set_data([
    'username' => 'folder_content_only', 'password' => $contentPassword, 'password2' => $contentPassword,
    'email' => 'contentonly@example.localhost', 'email2' => 'contentonly@example.localhost',
    'usergroup' => REGISTERED_GROUP_ID, 'regip' => '127.0.0.1',
]);
if ($contentHandler->validate_user()) {
    $contentHandler->insert_user();
}
$contentUid = (int)$db->fetch_field($db->simple_select('users', 'uid', "username='folder_content_only'"), 'uid');
$contentFolder = (int)$mg->createFolder($contentUid, 'Survives content cleanup');
$contentEntry = $insertEntry($gallery, $contentUid, 0, 'content-entry');
$check($mg->addEntryToFolder($contentFolder, $contentEntry), 'content-only membership before cleanup');
$contentOnly = new UserDataHandler();
$contentOnly->delete_content([$contentUid]);
$check(
    (int)$db->fetch_field($db->simple_select('users', 'COUNT(uid) AS c', "uid='{$contentUid}'"), 'c') === 1,
    'content-only cleanup preserves user account'
);
$check(
    (int)$db->fetch_field($db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "user_id='{$contentUid}'"), 'c') === 1,
    'content-only cleanup preserves owned folder'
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