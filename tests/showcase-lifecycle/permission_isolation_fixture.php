<?php
/**
 * Semantic permission isolation: distinct outcomes per showcase, stable after both exist.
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

global $db, $mybb, $cache, $lang;

use MyShowcase\Entity\PermissionEntity;
use MyShowcase\Enum\CacheDataTypes;
use MyShowcase\Enum\UserPermissions;
use MyShowcase\Repository\PermissionsRepository;
use MyShowcase\Service\CacheManager;
use MyShowcase\Showcase;

use const MyShowcase\Plugin\Core\GUEST_GROUP_ID;
use const MyShowcase\Plugin\Core\TABLES_DATA;

$cacheManager = new CacheManager($db, $cache);
$cacheManager->update(CacheDataTypes::Config);

$showcases = [];
$query = $db->simple_select('myshowcase_config', 'showcase_id,route_identifier', '', ['order_by' => 'showcase_id', 'order_dir' => 'ASC', 'limit' => 2]);
while ($row = $db->fetch_array($query)) {
    $showcases[] = ['id' => (int)$row['showcase_id'], 'route' => (string)$row['route_identifier']];
}
if (count($showcases) < 2) {
    fwrite(STDERR, "need at least two showcases\n");
    exit(2);
}

[$first, $second] = $showcases;
$permCol = UserPermissions::EntriesCanPost;

$seedShowcasePermission = static function (int $showcaseId, int $groupId, int $entriesCanPost) use ($db): void {
    $db->delete_query('myshowcase_permissions', "showcase_id='{$showcaseId}' AND group_id='{$groupId}'");
    $row = array_merge(
        PermissionsRepository::defaultValues(),
        ['showcase_id' => $showcaseId, 'group_id' => $groupId, UserPermissions::EntriesCanPost => $entriesCanPost]
    );
    foreach ($row as $column => $value) {
        if (!isset(TABLES_DATA['myshowcase_permissions'][$column]) && !in_array($column, ['showcase_id', 'group_id'], true)) {
            unset($row[$column]);
        }
    }
    $db->insert_query('myshowcase_permissions', $row);
};

$seedShowcasePermission($first['id'], (int)GUEST_GROUP_ID, PermissionEntity::BOOLEAN_TYPE_ALLOW);
$seedShowcasePermission($second['id'], (int)GUEST_GROUP_ID, PermissionEntity::BOOLEAN_TYPE_DISALLOW);
$cacheManager->update(CacheDataTypes::Permissions);

$mybb->user = ['uid' => 0, 'usergroup' => (int)GUEST_GROUP_ID, 'additionalgroups' => '', 'displaygroup' => (int)GUEST_GROUP_ID, 'username' => 'Guest'];

$errors = [];

$assertShowcase = static function (Showcase $showcase, string $route, bool $expectPost, string $label) use (&$errors): void {
    $canPost = $showcase->current_user->hasPermission(UserPermissions::EntriesCanPost);
    $groupRow = $showcase->groupPermissionsGet((int)GUEST_GROUP_ID);
    $groupCanPost = (int)($groupRow[UserPermissions::EntriesCanPost] ?? 0) === PermissionEntity::BOOLEAN_TYPE_ALLOW;

    if ($showcase->showcase->route_identifier !== $route) {
        $errors[] = "{$label}: wrong route {$showcase->showcase->route_identifier}";
    }
    if ($canPost !== $expectPost) {
        $errors[] = "{$label}: user entries_can_post expected " . ($expectPost ? 'allow' : 'deny');
    }
    if ($groupCanPost !== $expectPost) {
        $errors[] = "{$label}: groupPermissionsGet entries_can_post expected " . ($expectPost ? 'allow' : 'deny');
    }
};

try {
    $a = new Showcase($db, $mybb, $cache, $lang, route_identifier: $first['route']);
    $aBefore = $a->current_user->hasPermission(UserPermissions::EntriesCanPost);
    $assertShowcase($a, $first['route'], true, 'A-before-B');

    $b = new Showcase($db, $mybb, $cache, $lang, route_identifier: $second['route']);
    $assertShowcase($b, $second['route'], false, 'B-after-A');
    $assertShowcase($a, $first['route'], true, 'A-after-B');

    $b2 = new Showcase($db, $mybb, $cache, $lang, route_identifier: $second['route']);
    $assertShowcase($b2, $second['route'], false, 'B-first');
    $a2 = new Showcase($db, $mybb, $cache, $lang, route_identifier: $first['route']);
    $assertShowcase($a2, $first['route'], true, 'A-second');
    $assertShowcase($b2, $second['route'], false, 'B-after-A2');

    $ok = $errors === []
        && $aBefore === true
        && $a->current_user->hasPermission(UserPermissions::EntriesCanPost) !== $b->current_user->hasPermission(UserPermissions::EntriesCanPost);

    echo json_encode([
        'ok' => $ok,
        'errors' => $errors,
        'a_route' => $first['route'],
        'b_route' => $second['route'],
        'a_can_post' => $a->current_user->hasPermission(UserPermissions::EntriesCanPost),
        'b_can_post' => $b->current_user->hasPermission(UserPermissions::EntriesCanPost),
        'synthetic_guest_session' => true,
    ], JSON_UNESCAPED_SLASHES) . "\n";
    exit($ok ? 0 : 1);
} catch (Throwable $throwable) {
    echo json_encode(['ok' => false, 'error' => $throwable->getMessage(), 'errors' => $errors], JSON_UNESCAPED_SLASHES) . "\n";
    exit(2);
}