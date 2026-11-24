<?php

declare(strict_types=1);

/**
 * Folder domain checks (Batch 1): visibility validation and repository guardrails. No MyBB board required.
 *
 *     php tests/folders/run.php
 */

error_reporting(E_ALL);

define('IN_MYBB', 1);
define('MyShowcase\SETTINGS', ['slugLength' => 10]);
define('MyShowcase\DEBUG', false);
define('MyShowcase\ROOT', dirname(__DIR__, 2) . '/Upload/inc/plugins/myshowcase');
define('TIME_NOW', 1_700_000_000);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'MyShowcase\\')) {
        $file = \MyShowcase\ROOT . '/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    }
});

require_once \MyShowcase\ROOT . '/Plugin/Core.php';

use MyShowcase\Enum\FolderVisibilities;

use const MyShowcase\Plugin\Core\TABLES_DATA;

$failures = 0;
$passes = 0;

function check(bool $condition, string $name): void
{
    global $failures, $passes;

    if ($condition) {
        ++$passes;
    } else {
        ++$failures;
        echo "FAIL {$name}\n";
    }
}

check(FolderVisibilities::isValid(FolderVisibilities::Public), 'public visibility accepted');
check(FolderVisibilities::isValid(FolderVisibilities::Members), 'members visibility accepted');
check(FolderVisibilities::isValid(FolderVisibilities::Private), 'private visibility accepted');
check(!FolderVisibilities::isValid(3), 'password-as-visibility level rejected');
check(isset(TABLES_DATA['myshowcase_folders']['public_id']['unique_key']), 'folders public_id unique in TABLES_DATA');
check(isset(TABLES_DATA['myshowcase_folder_entries']['unique_keys']['folder_entry_uq']), 'folder entry unique key present');

echo "{$passes} passed, {$failures} failed\n";

exit($failures > 0 ? 1 : 0);