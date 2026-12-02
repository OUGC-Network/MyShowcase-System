<?php

declare(strict_types=1);

/**
 * PHPStan bootstrap. Requires MYBB_BOARD_ROOT and MYBB_VENDOR_AUTOLOAD.
 */

define('IN_MYBB', 1);
define('THIS_SCRIPT', 'phpstan');

$boardRoot = getenv('MYBB_BOARD_ROOT') ?: '';
$vendorAutoload = getenv('MYBB_VENDOR_AUTOLOAD') ?: '';

if ($boardRoot === '' || !is_dir($boardRoot)) {
    throw new RuntimeException('Set MYBB_BOARD_ROOT to a MyBB 1.9 checkout (approved reference with inc/vendor).');
}

if ($vendorAutoload === '') {
    $vendorAutoload = rtrim($boardRoot, '/') . '/inc/vendor/autoload.php';
}

if (!is_file($vendorAutoload)) {
    throw new RuntimeException('MyBB vendor autoload not found. Run composer install in the board root or set MYBB_VENDOR_AUTOLOAD.');
}

require_once $vendorAutoload;

if (!defined('MyShowcase\\SETTINGS')) {
    define('MyShowcase\SETTINGS', ['slugLength' => 10]);
}
if (!defined('MyShowcase\\DEBUG')) {
    define('MyShowcase\DEBUG', false);
}

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'MyShowcase\\')) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
}, true, true);

require_once __DIR__ . '/Plugin/Core.php';

if (!defined('TIME_NOW')) {
    define('TIME_NOW', 1_700_000_000);
}