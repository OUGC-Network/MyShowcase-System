<?php
declare(strict_types=1);
define('IN_MYBB', 1);
define('NO_ONLINE', 1);
$_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
require './inc/init.php';
require_once MYBB_ROOT . 'inc/plugins/myshowcase.php';
use MyShowcase\Entity\UserEntity;
use MyShowcase\Util\BuildShowcase;
$showcase = (new BuildShowcase())->getShowcase(routeIdentifier: $argv[1] ?? 'gallery');
$ctx = $showcase->context->current_user;
$ref = new ReflectionProperty($showcase, 'current_user');
$canonicalInit = $ref->isInitialized($showcase);
$canonical = $canonicalInit ? $showcase->current_user : null;
$beforeFix = $ctx instanceof UserEntity && !$canonicalInit;
echo json_encode(['before_fix_expected' => $beforeFix, 'context_ok' => $ctx instanceof UserEntity, 'canonical_initialized' => $canonicalInit], JSON_UNESCAPED_SLASHES) . "\n";
exit($beforeFix ? 0 : 1);
