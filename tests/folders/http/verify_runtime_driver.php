<?php

declare(strict_types=1);

define('IN_MYBB', 1);
define('NO_ONLINE', 1);

require './inc/init.php';

global $db;

$writeLink = property_exists($db, 'write_link') ? $db->write_link : null;
$writeType = is_object($writeLink) ? $writeLink::class : (is_resource($writeLink) ? get_resource_type($writeLink) : gettype($writeLink));

echo json_encode([
    'driver' => $db::class,
    'write_link' => $writeType,
], JSON_UNESCAPED_SLASHES) . "\n";