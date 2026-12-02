<?php
/**
 * Assert retained Symfony classes originate from the board MyBB vendor directory.
 */

declare(strict_types=1);

define('IN_MYBB', 1);
define('NO_ONLINE', 1);

require './inc/init.php';

$boardRoot = realpath(MYBB_ROOT);
$mybbVendor = realpath($boardRoot . '/inc/vendor');
if ($mybbVendor === false) {
    fwrite(STDERR, "MyBB vendor missing\n");
    exit(2);
}

$classes = [
    \Symfony\Component\Routing\Route::class,
    \Symfony\Component\Routing\RouteCollection::class,
    \Symfony\Component\Routing\Matcher\UrlMatcher::class,
    \Symfony\Component\Routing\Generator\UrlGenerator::class,
    \Symfony\Component\Routing\Exception\ResourceNotFoundException::class,
    \Symfony\Component\HttpFoundation\Request::class,
    \Symfony\Component\String\Slugger\AsciiSlugger::class,
    \Symfony\Component\EventDispatcher\EventDispatcher::class,
    \Symfony\Contracts\EventDispatcher\Event::class,
];

$pluginVendor = realpath(MYBB_ROOT . 'inc/plugins/myshowcase/vendor');
$rows = [];
$ok = true;

foreach ($classes as $class) {
    $exists = class_exists($class) || interface_exists($class);
    $file = $exists ? realpath((new ReflectionClass($class))->getFileName() ?: '') : false;
    $fromMybb = is_string($file) && str_starts_with($file, $mybbVendor . DIRECTORY_SEPARATOR);
    $fromPlugin = $pluginVendor && is_string($file) && str_starts_with($file, $pluginVendor . DIRECTORY_SEPARATOR);
    $rowOk = $exists && $fromMybb && !$fromPlugin;
    $ok = $ok && $rowOk;
    $rows[] = ['class' => $class, 'file' => $file, 'ok' => $rowOk];
}

echo json_encode([
    'ok' => $ok,
    'mybb_vendor' => $mybbVendor,
    'plugin_vendor_present' => $pluginVendor !== false,
    'classes' => $rows,
], JSON_UNESCAPED_SLASHES) . "\n";
exit($ok ? 0 : 1);