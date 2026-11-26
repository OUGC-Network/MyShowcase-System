<?php

declare(strict_types=1);

/**
 * Supplementary coordinator contract checks (not a three-engine board run).
 */

define('MyShowcase\ROOT', dirname(__DIR__, 2) . '/Upload/inc/plugins/myshowcase');

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'MyShowcase\\')) {
        $file = \MyShowcase\ROOT . '/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    }
});

use MyShowcase\Repository\FolderConnectionTransactionCoordinator;
use MyShowcase\Repository\FoldersRepository;

$passes = 0;
$failures = [];

$check = static function (bool $condition, string $name) use (&$passes, &$failures): void {
    if ($condition) {
        ++$passes;
    } else {
        $failures[] = $name;
        echo "FAIL {$name}\n";
    }
};

$unknownDriver = new stdClass();
$check(
    FolderConnectionTransactionCoordinator::connectionTransactionState($unknownDriver)
        === FolderConnectionTransactionCoordinator::STATE_UNKNOWN,
    'coordinator indeterminate state for unsupported driver surface'
);

$tmp = tempnam(sys_get_temp_dir(), 'msc-coord-');
if ($tmp !== false) {
    $pdoA = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdoB = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $wrapA = (object)['write_link' => $pdoA];
    $wrapB = (object)['write_link' => $pdoB];
    $rootA = FolderConnectionTransactionCoordinator::connectionRoot($wrapA);
    $rootB = FolderConnectionTransactionCoordinator::connectionRoot($wrapB);
    $check($rootA !== $rootB, 'coordinator distinct PDO roots stay independent');
    @unlink($tmp);
}

$repository = (new ReflectionClass(FoldersRepository::class))->newInstanceWithoutConstructor();
$indeterminateRefused = false;

try {
    FolderConnectionTransactionCoordinator::assertCanAcquire($unknownDriver, $repository);
} catch (RuntimeException) {
    $indeterminateRefused = true;
}

$check($indeterminateRefused, 'coordinator refuses acquisition before start when state is indeterminate');
$check(!$repository->ownsTransaction(), 'coordinator did not register ownership after indeterminate refusal');

echo json_encode(['passes' => $passes, 'failures' => $failures], JSON_UNESCAPED_SLASHES) . "\n";
exit($failures === [] ? 0 : 1);