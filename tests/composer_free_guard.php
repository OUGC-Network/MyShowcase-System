<?php

declare(strict_types=1);

/**
 * Repository safeguard: MyShowcase must not reintroduce Composer projects or the removed DI architecture.
 *
 *   php tests/composer_free_guard.php
 *   php tests/composer_free_guard.php --scan-local
 *
 * --scan-local also inspects gitignored Composer trees under Upload/ (not MyBB inc/vendor).
 */

$repoRoot = realpath(dirname(__DIR__)) ?: '';
if ($repoRoot === '') {
    fwrite(STDERR, "Could not resolve repository root.\n");
    exit(2);
}

$scanLocal = in_array('--scan-local', $argv, true);
$failures = [];

$forbiddenComposerRoots = [
    $repoRoot,
    $repoRoot . '/Upload',
    $repoRoot . '/Upload/inc/plugins/myshowcase',
];

foreach ($forbiddenComposerRoots as $root) {
    foreach (['composer.json', 'composer.lock', 'composer.phar'] as $name) {
        $path = $root . '/' . $name;
        if (is_file($path)) {
            $failures[] = "Composer manifest must not exist: {$path}";
        }
    }
}

$forbiddenVendorRoots = [
    $repoRoot . '/Upload/vendor',
    $repoRoot . '/Upload/inc/plugins/myshowcase/vendor',
];

foreach ($forbiddenVendorRoots as $vendorDir) {
    if (is_dir($vendorDir)) {
        $autoload = $vendorDir . '/autoload.php';
        if (is_file($autoload)) {
            $failures[] = "MyShowcase-owned vendor autoload must not exist: {$autoload}";
        }
    }
}

$pluginSrc = $repoRoot . '/Upload/inc/plugins/myshowcase/src';
$removed = [
    $pluginSrc . '/Container.php',
    $pluginSrc . '/ShowcaseContext.php',
];
foreach ($removed as $file) {
    if (is_file($file)) {
        $failures[] = 'Removed architecture file still present: ' . str_replace($repoRoot . '/', '', $file);
    }
}

$uploadRoot = $repoRoot . '/Upload';
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($uploadRoot, FilesystemIterator::SKIP_DOTS)
);
foreach ($iterator as $fileInfo) {
    if (!$fileInfo->isFile() || $fileInfo->getExtension() !== 'php') {
        continue;
    }
    $path = $fileInfo->getPathname();
    if (str_contains($path, '/vendor/') || str_contains($path, '/.claude/')) {
        continue;
    }
    $contents = file_get_contents($path);
    if ($contents === false) {
        continue;
    }
    foreach (
        [
            'Symfony\\Component\\DependencyInjection',
            'ContainerBuilder',
            'use MyShowcase\\Container;',
            'use MyShowcase\\ShowcaseContext;',
        ] as $needle
    ) {
        if (str_contains($contents, $needle)) {
            $rel = str_replace($repoRoot . '/', '', $path);
            $failures[] = "Forbidden reference `{$needle}` in {$rel}";
            break;
        }
    }
}

$bootstrap = $repoRoot . '/Upload/inc/plugins/myshowcase.php';
if (is_readable($bootstrap)) {
    $boot = file_get_contents($bootstrap) ?: '';
    if (preg_match('/vendor\/autoload\.php/', $boot)) {
        $failures[] = 'Plugin bootstrap must not require plugin vendor/autoload.php';
    }
}

if ($scanLocal) {
    $extraRoots = [$repoRoot . '/vendor'];
    foreach ($extraRoots as $root) {
        if (is_dir($root) && is_file($root . '/autoload.php')) {
            $failures[] = "Local Composer vendor tree present (remove manually): {$root}";
        }
    }
}

if ($failures !== []) {
    foreach ($failures as $message) {
        fwrite(STDERR, "FAIL {$message}\n");
    }
    exit(1);
}

echo "PASS composer-free guard (" . ($scanLocal ? 'with --scan-local' : 'tracked scan') . ")\n";
exit(0);