<?php

declare(strict_types=1);

use const MyShowcase\Plugin\Core\REGISTERED_GROUP_ID;

require_once MYBB_ROOT . 'inc/datahandlers/user.php';

$ownerBPassword = bin2hex(random_bytes(8));
$ownerBHandler = new UserDataHandler('insert');
$ownerBHandler->set_data([
  'username' => 'folder_owner_b', 'password' => $ownerBPassword, 'password2' => $ownerBPassword,
  'email' => 'folderb@example.localhost', 'email2' => 'folderb@example.localhost',
  'usergroup' => REGISTERED_GROUP_ID, 'regip' => '127.0.0.1',
]);
$check($ownerBHandler->validate_user() && $ownerBHandler->insert_user(), 'second owner account created');
$ownerB = (int)$db->fetch_field($db->simple_select('users', 'uid', "username='folder_owner_b'"), 'uid');

$db->update_query('myshowcase_config', ['folders_max_per_user' => 1], "showcase_id='{$gallery}'");
$ownerBCap = (int)$mg->createFolder($ownerB, 'Owner B cap one');
$check($ownerBCap > 0 && !$mg->createFolder($ownerB, 'Owner B cap two refused'), 'per-owner gallery cap enforced');
$memberFolderCount = (int)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "showcase_id='{$gallery}' AND user_id='{$memberUid}'"),
    'c'
);
$check($ownerBCap > 0 && $memberFolderCount > 1, 'independent owner caps');
$db->update_query('myshowcase_config', ['folders_max_per_user' => 0], "showcase_id='{$gallery}'");

$multiEntry = $insertEntry($gallery, $memberUid, 0, 'multi-owner-entry');
$ownerAFolder = (int)$mg->createFolder($memberUid, 'Owner A multi');
$ownerBFolder = (int)$mg->createFolder($ownerB, 'Owner B multi');
$db->update_query('myshowcase_config', ['folders_multiple_membership' => 0], "showcase_id='{$gallery}'");
$check($mg->addEntryToFolder($ownerAFolder, $multiEntry), 'owner A membership with multi disabled');
$check($mg->addEntryToFolder($ownerBFolder, $multiEntry), 'different owner may add same entry');
$db->update_query('myshowcase_config', ['folders_multiple_membership' => 1], "showcase_id='{$gallery}'");

$preserveEntry = $insertEntry($gallery, $memberUid, 0, 'preserve-multi');
$preserveFolderA = (int)$mg->createFolder($memberUid, 'Preserve A');
$preserveFolderB = (int)$mg->createFolder($memberUid, 'Preserve B');
$check($mg->addEntryToFolder($preserveFolderA, $preserveEntry) && $mg->addEntryToFolder($preserveFolderB, $preserveEntry), 'dual membership before disable');
$db->update_query('myshowcase_config', ['folders_multiple_membership' => 0], "showcase_id='{$gallery}'");
$check(
    (int)$db->fetch_field($db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c', "entry_id='{$preserveEntry}'"), 'c') === 2,
    'existing multiple memberships survive disabling'
);
$check(!$mg->addEntryToFolder($preserveFolderA, $preserveEntry), 'new membership refused after disable');
$check($mg->removeEntryFromFolder($preserveFolderB, $preserveEntry), 'removal still allowed after disable');
$db->update_query('myshowcase_config', ['folders_multiple_membership' => 1], "showcase_id='{$gallery}'");

$capOwnerPassword = bin2hex(random_bytes(8));
$capOwnerHandler = new UserDataHandler('insert');
$capOwnerHandler->set_data([
    'username' => 'folder_cap_owner', 'password' => $capOwnerPassword, 'password2' => $capOwnerPassword,
    'email' => 'capowner@example.localhost', 'email2' => 'capowner@example.localhost',
    'usergroup' => REGISTERED_GROUP_ID, 'regip' => '127.0.0.1',
]);
$check($capOwnerHandler->validate_user() && $capOwnerHandler->insert_user(), 'cap preservation owner created');
$capOwner = (int)$db->fetch_field($db->simple_select('users', 'uid', "username='folder_cap_owner'"), 'uid');
$db->update_query('myshowcase_config', ['folders_max_per_user' => 2], "showcase_id='{$gallery}'");
$capKeep1 = (int)$mg->createFolder($capOwner, 'Cap keep one');
$capKeep2 = (int)$mg->createFolder($capOwner, 'Cap keep two');
$db->update_query('myshowcase_config', ['folders_max_per_user' => 1], "showcase_id='{$gallery}'");
$check(
    $capKeep1 > 0 && $capKeep2 > 0
    && (int)$db->fetch_field($db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "user_id='{$capOwner}' AND showcase_id='{$gallery}'"), 'c') === 2
    && !$mg->createFolder($capOwner, 'Cap keep three refused'),
    'lower cap preserves existing folders'
);
$db->update_query('myshowcase_config', ['folders_max_per_user' => 0], "showcase_id='{$gallery}'");

$foreignEntry = $insertEntry($blog, $memberUid, 0, 'foreign-local-entry');
$check(!$mg->addEntryToFolder($ownerAFolder, $foreignEntry), 'missing local entry refused without partial insert');
$folderCountBeforeGhost = (int)$db->fetch_field($db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c'), 'c');
$check(!$mg->addEntryToFolder(999999, $multiEntry), 'missing folder refused without partial insert');
$check($folderCountBeforeGhost === (int)$db->fetch_field($db->simple_select('myshowcase_folder_entries', 'COUNT(folder_entry_id) AS c'), 'c'), 'missing folder refused with no membership writes');