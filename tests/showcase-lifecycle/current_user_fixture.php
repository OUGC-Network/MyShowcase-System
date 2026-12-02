<?php
/**
 * Final architecture: direct Showcase construction initializes current_user.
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

use MyShowcase\Entity\UserEntity;
use MyShowcase\Enum\CacheDataTypes;
use MyShowcase\Service\CacheManager;
use MyShowcase\Showcase;

$cacheManager = new CacheManager($db, $cache);
foreach ([CacheDataTypes::Config, CacheDataTypes::Permissions, CacheDataTypes::Fields] as $type) {
    $cacheManager->update($type);
}

$mybb->user = ['uid' => 0, 'usergroup' => 1, 'additionalgroups' => '', 'displaygroup' => 1, 'username' => 'Guest'];

try {
    $route = (string)$db->fetch_field(
        $db->simple_select('myshowcase_config', 'route_identifier', '', ['order_by' => 'showcase_id', 'order_dir' => 'ASC', 'limit' => 1]),
        'route_identifier'
    );

    $showcase = new Showcase($db, $mybb, $cache, $lang, route_identifier: $route);
    $currentUser = $showcase->current_user;

    $ok = $currentUser instanceof UserEntity
        && $currentUser->uid === (int)$mybb->user['uid'];

    echo json_encode([
        'ok' => $ok,
        'session_uid' => (int)$mybb->user['uid'],
        'current_user_uid' => $currentUser->uid ?? null,
        'route' => $route,
    ], JSON_UNESCAPED_SLASHES) . "\n";

    exit($ok ? 0 : 1);
} catch (Throwable $throwable) {
    echo json_encode([
        'ok' => false,
        'error' => $throwable->getMessage(),
    ], JSON_UNESCAPED_SLASHES) . "\n";
    exit(2);
}