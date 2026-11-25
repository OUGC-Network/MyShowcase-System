<?php

declare(strict_types=1);

use MyShowcase\Enum\FolderVisibilities;

$reportPath = dirname(__DIR__, 2) . '/features/http/integrity_report.php';
$clean = json_decode((string)shell_exec('php ' . escapeshellarg($reportPath) . ' 2>/dev/null'), true) ?: [];
$cleanOrphans = array_sum(array_column($clean['orphans'] ?? [], 'count'));
$check($cleanOrphans === 0, 'integrity report clean before corruption fixtures');

$badShowcase = 9_999_999;
$badUser = 9_999_998;
$db->insert_query('myshowcase_folders', [
    'public_id' => substr(md5('bad-showcase'), 0, 10),
    'showcase_id' => $badShowcase,
    'user_id' => $memberUid,
    'name' => 'bad showcase',
    'description' => '',
    'visibility' => FolderVisibilities::Public,
    'password' => '',
    'display_order' => 0,
    'dateline' => $when(),
    'update_dateline' => $when(),
]);
$db->insert_query('myshowcase_folders', [
    'public_id' => substr(md5('bad-user'), 0, 10),
    'showcase_id' => $gallery,
    'user_id' => $badUser,
    'name' => 'bad user',
    'description' => '',
    'visibility' => FolderVisibilities::Public,
    'password' => '',
    'display_order' => 0,
    'dateline' => $when(),
    'update_dateline' => $when(),
]);
$badFolder = (int)$db->insert_query('myshowcase_folders', [
    'public_id' => substr(md5('bad-folder'), 0, 10),
    'showcase_id' => $gallery,
    'user_id' => 0,
    'name' => 'zero owner',
    'description' => '',
    'visibility' => FolderVisibilities::Public,
    'password' => '',
    'display_order' => 0,
    'dateline' => $when(),
    'update_dateline' => $when(),
]);
$db->insert_query('myshowcase_folder_entries', [
    'folder_id' => $badFolder,
    'entry_id' => 888_001,
    'display_order' => 0,
    'dateline' => $when(),
]);
$db->insert_query('myshowcase_folder_entries', [
    'folder_id' => 9_999_997,
    'entry_id' => 888_002,
    'display_order' => 0,
    'dateline' => $when(),
]);
$collideEntry = 7001;
$insertEntry($blog, $memberUid, $collideEntry, 'b-collide', false);
$collideFolder = (int)$mg->createFolder($memberUid, 'cross hint');
$db->insert_query('myshowcase_folder_entries', [
    'folder_id' => $collideFolder,
    'entry_id' => $collideEntry,
    'display_order' => 0,
    'dateline' => $when(),
]);

$corrupt = json_decode((string)shell_exec('php ' . escapeshellarg($reportPath) . ' 2>/dev/null'), true) ?: [];
$orphans = $corrupt['orphans'] ?? [];
$check(($orphans['folders_without_showcase']['count'] ?? 0) === 1, 'integrity finds folder without showcase');
$check(($orphans['folders_without_user']['count'] ?? 0) === 1, 'integrity finds folder without user');
$check(($orphans['folder_invalid_owner']['count'] ?? 0) === 1, 'integrity finds folder owner zero');
$check(($orphans['folder_entries_without_entry']['count'] ?? 0) >= 1, 'integrity finds membership without local entry');
$check(($orphans['folder_entries_without_folder']['count'] ?? 0) === 1, 'integrity finds membership without folder');
$infoCount = (int)($corrupt['information']['folder_entries_possible_cross_showcase']['count'] ?? 0);
$check($infoCount >= 1, 'integrity reports possible cross showcase hint');

$db->delete_query('myshowcase_folder_entries', "folder_id='{$badFolder}' OR folder_id='9999997' OR folder_id='{$collideFolder}'");
$db->delete_query('myshowcase_folders', "folder_id='{$badFolder}' OR showcase_id='{$badShowcase}' OR user_id IN ('{$badUser}','0') OR folder_id='{$collideFolder}'");

$after = json_decode((string)shell_exec('php ' . escapeshellarg($reportPath) . ' 2>/dev/null'), true) ?: [];
$afterCount = array_sum(array_column($after['orphans'] ?? [], 'count'));
$check($afterCount === 0, 'integrity report clean after removing corruption fixtures');