<?php

declare(strict_types=1);

/**
 * Clears ACP login lockout on the default admin account for scratch-board harnesses.
 *
 *   php tests/folders/http/clear_admin_lockout.php
 */

define('IN_MYBB', 1);
define('NO_ONLINE', 1);

require './inc/init.php';

global $db;

$query = $db->simple_select('adminoptions', 'uid');

while ($row = $db->fetch_array($query)) {
    $uid = (int)$row['uid'];

    if ($uid < 1) {
        continue;
    }

    $db->update_query('users', [
        'loginattempts' => 0,
        'loginlockoutexpiry' => 0,
    ], "uid='{$uid}'");
    $db->update_query('adminoptions', [
        'loginattempts' => 0,
        'loginlockoutexpiry' => 0,
    ], "uid='{$uid}'");
    $db->delete_query('awaitingactivation', "uid='{$uid}' AND type='l'");
}

echo "ok\n";