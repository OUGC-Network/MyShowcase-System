<?php
/**
 * Direct Showcase construction invariants (board root).
 *
 *   php tests/showcase-lifecycle/direct_construct_fixture.php [route_identifier]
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

use MyShowcase\Entity\UserEntity;
use MyShowcase\Showcase;

$route = $argv[1] ?? '';

if ($route === '') {
    $route = (string)$db->fetch_field(
        $db->simple_select('myshowcase_config', 'route_identifier', '', ['order_by' => 'showcase_id', 'order_dir' => 'ASC', 'limit' => 1]),
        'route_identifier'
    );
}

if ($route === '') {
    fwrite(STDERR, "no showcase configured\n");
    exit(2);
}

global $db, $mybb, $cache, $lang;

$mybb->user = $mybb->user ?: ['uid' => 0, 'usergroup' => 1, 'additionalgroups' => '', 'displaygroup' => 1, 'username' => ''];

use MyShowcase\Enum\CacheDataTypes;
use MyShowcase\Service\CacheManager;

$cacheManager = new CacheManager($db, $cache);
foreach ([CacheDataTypes::Config, CacheDataTypes::Permissions, CacheDataTypes::Fields] as $type) {
    $cacheManager->update($type);
}

$errors = [];

try {
    $showcase = new Showcase($db, $mybb, $cache, $lang, route_identifier: $route);

    if (!$showcase->current_user instanceof UserEntity) {
        $errors[] = 'current_user not UserEntity';
    } elseif ($showcase->current_user->uid !== (int)$mybb->user['uid']) {
        $errors[] = 'current_user uid mismatch';
    }

    $ref = new ReflectionObject($showcase);
    foreach ($ref->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
        if ($property->isStatic()) {
            continue;
        }
        $name = $property->getName();
        if (in_array($name, ['database', 'mybb', 'cache', 'language', 'showcase_id'], true)) {
            continue;
        }
        if (!$property->isInitialized($showcase)) {
            $errors[] = "uninitialized public property: {$name}";
        }
    }

    $url = $showcase->routing->url(\MyShowcase\Enum\Routes::Main);
    if ($url === '') {
        $errors[] = 'routing url empty';
    }

    $ok = $errors === [];
    echo json_encode([
        'ok' => $ok,
        'errors' => $errors,
        'route' => $route,
        'url' => $url,
        'synthetic_guest_session' => true,
        'note' => 'Authenticated session integration requires features board user login; not covered here.',
    ], JSON_UNESCAPED_SLASHES) . "\n";
    exit($ok ? 0 : 1);
} catch (Throwable $throwable) {
    echo json_encode(['ok' => false, 'error' => $throwable->getMessage()], JSON_UNESCAPED_SLASHES) . "\n";
    exit(2);
}