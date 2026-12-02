<?php

declare(strict_types=1);

define('IN_MYBB', 1);
define('NO_ONLINE', 1);

$_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';

require './inc/init.php';
require_once MYBB_ROOT . 'inc/plugins/myshowcase.php';

global $db, $mybb, $cache, $lang;

use MyShowcase\Showcase;

try {
    new Showcase($db, $mybb, $cache, $lang, route_identifier: '__no_such_showcase__');
    echo json_encode(['ok' => false, 'error' => 'expected exception'], JSON_UNESCAPED_SLASHES) . "\n";
    exit(1);
} catch (RuntimeException $exception) {
    $ok = str_contains($exception->getMessage(), 'does not exist');
    echo json_encode(['ok' => $ok, 'message' => $exception->getMessage()], JSON_UNESCAPED_SLASHES) . "\n";
    exit($ok ? 0 : 1);
}