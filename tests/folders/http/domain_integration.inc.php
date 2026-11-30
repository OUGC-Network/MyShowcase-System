<?php

declare(strict_types=1);

use MyShowcase\Enum\CacheDataTypes;
use MyShowcase\Enum\ModeratorPermissions;
use MyShowcase\Enum\UserPermissions;
use MyShowcase\Repository\PermissionsRepository;
use MyShowcase\Service\CacheManager;
use MyShowcase\Service\JsonSync\JsonSchema;
use MyShowcase\Service\JsonSync\JsonValidator;
use MyShowcase\Util\BuildShowcase;

use const MyShowcase\Plugin\Core\GUEST_GROUP_ID;
use const MyShowcase\Plugin\Core\REGISTERED_GROUP_ID;

$showcaseColumns = JsonSchema::showcaseColumns();
foreach (['folders_enabled', 'folders_label_singular', 'folders_label_plural', 'folders_multiple_membership', 'folders_max_per_user'] as $folderKey) {
    $check(isset($showcaseColumns[$folderKey]), "json schema recognizes {$folderKey}");
}

$collectionName = (string)$db->fetch_field(
    $db->simple_select('myshowcase_config', 'collection_id', "showcase_id='{$gallery}'"),
    'collection_id'
);
$collectionFile = (string)$db->fetch_field(
    $db->simple_select('myshowcase_collections', 'name', "collection_id='{$collectionName}'"),
    'name'
);
$payload = [
    'type' => 'showcase',
    'version' => '1.0.0',
    'collection' => strtolower(preg_replace('/[^a-z0-9_\-]/i', '', $collectionFile) ?: 'gallery'),
    'folders_enabled' => 0,
    'folders_label_singular' => '',
    'folders_label_plural' => '',
    'folders_multiple_membership' => 1,
    'folders_max_per_user' => 0,
];
$errors = JsonValidator::validate($payload, 'showcase');
$check($errors === [], 'json validator accepts folder config defaults');

$cacheManager = new CacheManager($db, $cache);
$cacheManager->update(CacheDataTypes::Config);
$cacheManager->update(CacheDataTypes::Permissions);
$entity = (new BuildShowcase())->getShowcase($gallery)->context->showcase;
$check($entity instanceof \MyShowcase\Entity\ShowcaseEntity, 'showcase context exposes config entity');
$check(
    (int)$entity->folders_enabled === 0
    && (string)$entity->folders_label_singular === ''
    && (string)$entity->folders_label_plural === ''
    && (int)$entity->folders_multiple_membership === 1
    && (int)$entity->folders_max_per_user === 0,
    'showcase entity loads folder configuration'
);

$guestDefaults = array_merge(PermissionsRepository::defaultValues(), PermissionsRepository::globalGroupOverrides(GUEST_GROUP_ID));
$memberDefaults = array_merge(PermissionsRepository::defaultValues(), PermissionsRepository::globalGroupOverrides(REGISTERED_GROUP_ID));
$check(
    (int)($guestDefaults[UserPermissions::FoldersCanCreate] ?? -1) === 0
    && (int)($guestDefaults[UserPermissions::FoldersCanSetPassword] ?? -1) === 0,
    'guest folder defaults via repository path'
);
$check(
    (int)($memberDefaults[UserPermissions::FoldersCanCreate] ?? -1) === 1
    && (int)($memberDefaults[UserPermissions::FoldersCanAddOthersEntries] ?? -1) === 0
    && (int)($memberDefaults[UserPermissions::FoldersCanSetPassword] ?? -1) === 1,
    'registered folder defaults via repository path'
);

$ctx = (new BuildShowcase())->getShowcase($gallery)->context;
$ctx->users_manager->addUser([
    'uid' => $memberUid,
    'usergroup' => REGISTERED_GROUP_ID,
    'username' => 'member1',
]);
$memberUser = $ctx->users_manager->getUserByID($memberUid);
$check(
    $memberUser !== false
    && (int)$memberUser->getPermission(UserPermissions::FoldersCanCreate) === 1
    && (int)$memberUser->getPermission(UserPermissions::FoldersCanAddOthersEntries) === 0
    && (int)$memberUser->getPermission(UserPermissions::FoldersCanSetPassword) === 1,
    'runtime permission resolution retains registered folder flags'
);
$check(
    !isset($permCache[0][REGISTERED_GROUP_ID][ModeratorPermissions::FoldersCanManage]),
    'folder moderator flag not cached as global permission'
);

$modUid = (int)$db->fetch_field($db->simple_select('users', 'uid', "username='member1'", ['limit' => 1]), 'uid');
if ($modUid > 0 && !$db->fetch_field($db->simple_select('myshowcase_moderators', 'moderator_id', "showcase_id='{$gallery}' AND user_id='{$modUid}'"), 'moderator_id')) {
    $db->insert_query('myshowcase_moderators', [
        'showcase_id' => $gallery,
        'user_id' => $modUid,
        'group_id' => 3,
        'folders_can_manage' => 0,
    ]);
}
$cacheManager->update(CacheDataTypes::Moderators);
$moderatorSchemaFlag = false;
foreach ($db->show_fields_from('myshowcase_moderators') as $field) {
    $name = (string)($field['Field'] ?? $field['name'] ?? '');
    if ($name === ModeratorPermissions::FoldersCanManage) {
        $moderatorSchemaFlag = true;
        break;
    }
}
$check($moderatorSchemaFlag, 'moderator schema exposes folders_can_manage column');

$mainBefore = (int)($memberDefaults[UserPermissions::MainCanView] ?? -1);
$check($mainBefore === 1, 'unrelated entry permission defaults preserved');

$check(!$db->field_exists('folder_id', 'myshowcase_attachments'), 'entry attachment export table has no folder coupling');