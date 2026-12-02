<?php

declare(strict_types=1);

define('IN_MYBB', 1);
$_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
require './inc/init.php';
echo json_encode(['php_version' => PHP_VERSION, 'sapi' => PHP_SAPI], JSON_UNESCAPED_SLASHES) . "\n";