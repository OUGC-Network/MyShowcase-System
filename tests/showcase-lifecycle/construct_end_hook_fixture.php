<?php
/**
 * Assert system_showcase_construct_end observes fully initialized state.
 */

declare(strict_types=1);

define('IN_MYBB', 1);
define('NO_ONLINE', 1);

$_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
$_SERVER['QUERY_STRING'] ??= '';

require './inc/init.php';

if (is_readable(MYBB_ROOT . 'inc/plugins/myshowcase.php')) {
    require_once MYBB_ROOT . 'inc/plugins/myshowcase.php';
}

global $db, $mybb, $cache, $lang, $plugins;

use MyShowcase\Enum\CacheDataTypes;
use MyShowcase\Enum\Routes;
use MyShowcase\Entity\UserEntity;
use MyShowcase\Service\CacheManager;
use MyShowcase\Showcase;

$cacheManager = new CacheManager($db, $cache);
foreach ([CacheDataTypes::Config, CacheDataTypes::Permissions, CacheDataTypes::Fields, CacheDataTypes::AttachmentTypes] as $type) {
    $cacheManager->update($type);
}

$row = $db->fetch_array($db->simple_select('myshowcase_config', 'showcase_id,route_identifier', '', ['order_by' => 'showcase_id', 'order_dir' => 'ASC', 'limit' => 1]));
if (!$row) {
    fwrite(STDERR, "no showcase\n");
    exit(2);
}
$showcaseId = (int)$row['showcase_id'];
$route = (string)$row['route_identifier'];

$db->update_query(
    'attachtypes',
    ['myshowcase_ids' => (string)$showcaseId, 'enabled' => 1],
    "extension='png'"
);
$cacheManager->update(CacheDataTypes::AttachmentTypes);

$expectPngType = true;
$mybb->user = ['uid' => 0, 'usergroup' => 1, 'additionalgroups' => '', 'displaygroup' => 1, 'username' => 'Guest'];

$observed = ['ok' => false, 'errors' => []];

$hook = static function ($arg) use (&$observed, $mybb, $route, $expectPngType, $showcaseId): void {
    if (!$arg instanceof Showcase) {
        $observed['errors'][] = 'hook payload not Showcase';
        return;
    }
    $showcase = $arg;

    if (!$showcase->current_user instanceof UserEntity) {
        $observed['errors'][] = 'current_user not UserEntity';
    } elseif ($showcase->current_user->uid !== (int)$mybb->user['uid']) {
        $observed['errors'][] = 'current_user uid mismatch (synthetic guest session)';
    }

    if ($showcase->showcase === null || $showcase->showcase->route_identifier !== $route) {
        $observed['errors'][] = 'selected showcase entity mismatch';
    }

    $hasPng = false;
    foreach ($showcase->attachment_types as $typeData) {
        if (is_array($typeData) && ($typeData['file_extension'] ?? '') === 'png') {
            $hasPng = true;
            break;
        }
    }
    if ($expectPngType && !$hasPng) {
        $observed['errors'][] = 'attachment_types missing png extension entry';
    }

    if ($showcase->custom_fields !== $showcase->custom_fields_collection) {
        $observed['errors'][] = 'custom_fields alias mismatch';
    }

    foreach (['entries_manager', 'folders_manager', 'comments_manager', 'attachments_manager', 'render_manager', 'users_manager', 'entries_repository', 'routing'] as $prop) {
        if (!isset($showcase->$prop)) {
            $observed['errors'][] = "missing {$prop}";
        }
    }

    $ref = new ReflectionObject($showcase);
    foreach ($ref->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
        if ($property->isStatic()) {
            continue;
        }
        if (!$property->isInitialized($showcase)) {
            $observed['errors'][] = 'hook uninitialized: ' . $property->getName();
        }
    }

    if (!is_array($mybb->input) || !array_key_exists('page', $mybb->input) || (int)$mybb->input['page'] < 1) {
        $observed['errors'][] = 'page not normalized';
    }

    if ($showcase->routing->url(Routes::Main) === '') {
        $observed['errors'][] = 'routing not usable in hook';
    }

    if ($showcase->showcase->showcase_id !== $showcaseId) {
        $observed['errors'][] = 'showcase_id mismatch';
    }

    $observed['ok'] = $observed['errors'] === [];
};

$plugins->add_hook('myshowcase_system_system_showcase_construct_end', $hook);

try {
    new Showcase($db, $mybb, $cache, $lang, route_identifier: $route);
    echo json_encode($observed, JSON_UNESCAPED_SLASHES) . "\n";
    exit($observed['ok'] ? 0 : 1);
} catch (Throwable $throwable) {
    echo json_encode(['ok' => false, 'error' => $throwable->getMessage()], JSON_UNESCAPED_SLASHES) . "\n";
    exit(2);
}