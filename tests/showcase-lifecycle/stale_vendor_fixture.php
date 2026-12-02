<?php
/**
 * Synthetic stale plugin vendor trap (not a full upgrade scenario).
 */

declare(strict_types=1);

define('IN_MYBB', 1);
define('NO_ONLINE', 1);

$_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
$_SERVER['QUERY_STRING'] ??= '';

$errors = [];

require './inc/init.php';

$trapAutoload = MYBB_ROOT . 'inc/plugins/myshowcase/vendor/autoload.php';
if (!is_readable($trapAutoload)) {
    $errors[] = 'trap autoload missing';
}

if (is_readable(MYBB_ROOT . 'inc/plugins/myshowcase.php')) {
    require_once MYBB_ROOT . 'inc/plugins/myshowcase.php';
}

if (!empty($GLOBALS['myshowcase_obsolete_vendor_loaded'])) {
    $errors[] = 'obsolete autoload executed';
}

if (!is_dir(MYBB_ROOT . 'inc/plugins/myshowcase/vendor')) {
    $errors[] = 'obsolete vendor directory removed unexpectedly';
}

$boardRoot = realpath(MYBB_ROOT);
$mybbVendor = realpath($boardRoot . '/inc/vendor');
if ($mybbVendor === false) {
    $errors[] = 'MyBB vendor missing';
}

use MyShowcase\Enum\CacheDataTypes;
use MyShowcase\Enum\Routes;
use MyShowcase\Service\CacheManager;
use MyShowcase\Showcase;

global $db, $mybb, $cache, $lang;

try {
    $cacheManager = new CacheManager($db, $cache);
    $cacheManager->update(CacheDataTypes::Config);

    $route = (string)$db->fetch_field(
        $db->simple_select('myshowcase_config', 'route_identifier', '', ['order_by' => 'showcase_id', 'order_dir' => 'ASC', 'limit' => 1]),
        'route_identifier'
    );

    $showcase = new Showcase($db, $mybb, $cache, $lang, route_identifier: $route);
    $url = $showcase->routing->url(Routes::Main);
    if ($url === '') {
        $errors[] = 'routing url empty';
    }

    $file = realpath((new ReflectionClass(\Symfony\Component\Routing\Route::class))->getFileName() ?: '');
    if (!is_string($file) || !str_starts_with($file, $mybbVendor . DIRECTORY_SEPARATOR)) {
        $errors[] = 'Route class not from MyBB vendor';
    }

    if (!empty($GLOBALS['myshowcase_obsolete_vendor_loaded'])) {
        $errors[] = 'autoload loaded after Showcase construction';
    }
} catch (Throwable $throwable) {
    $errors[] = $throwable->getMessage();
}

$ok = $errors === [];
echo json_encode([
    'ok' => $ok,
    'errors' => $errors,
    'synthetic_trap_only' => true,
], JSON_UNESCAPED_SLASHES) . "\n";
exit($ok ? 0 : 1);