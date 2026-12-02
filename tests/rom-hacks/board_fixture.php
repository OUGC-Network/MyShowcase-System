<?php
/**
 * Board-side helper for tests/rom-hacks/run.php (run from board root):
 *   php <repo>/tests/rom-hacks/board_fixture.php <command> [args...]
 */
declare(strict_types=1);

define('IN_MYBB', 1);
define('NO_ONLINE', 1);

$_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
$_SERVER['QUERY_STRING'] ??= '';

require './inc/init.php';

$lang->load('myshowcase');

use MyShowcase\Service\CacheManager;
use MyShowcase\Util\BuildShowcase;
use MyShowcase\Util\XmlFile;
use MyShowcase\Service\EntriesImporter;
use MyShowcase\Enum\CacheDataTypes;

use const MyShowcase\Plugin\Core\TABLES_DATA;

$out = static fn(mixed $v) => print(json_encode($v, JSON_UNESCAPED_SLASHES) . "\n");
$command = $argv[1] ?? '';
$repoRoot = getenv('MYSHOWCASE_REPO_ROOT') ?: dirname(__DIR__, 2);

$rebuild = static function () use ($db, $cache): void {
    (new CacheManager($db, $cache))->update(CacheDataTypes::Config);
    (new CacheManager($db, $cache))->update(CacheDataTypes::Collections);
    (new CacheManager($db, $cache))->update(CacheDataTypes::Fields);
    (new CacheManager($db, $cache))->update(CacheDataTypes::FieldData);
    (new CacheManager($db, $cache))->update(CacheDataTypes::Permissions);
    (new CacheManager($db, $cache))->update(CacheDataTypes::AttachmentTypes);
};

$view = ['main_can_view', 'entries_can_view', 'comments_can_view', 'attachments_can_view', 'attachments_can_download'];
$member = array_merge($view, ['entries_can_post', 'entries_can_update', 'entries_can_copy', 'comments_can_post', 'comments_can_update', 'attachments_can_upload', 'attachments_can_update']);

switch ($command) {
    case 'board-ready':
        $db->update_query('settings', ['value' => '0'], "name='boardclosed'");
        $db->update_query('settings', ['value' => '0'], "name='bbclosed'");
        rebuild_settings();
        $db->update_query('myshowcase_config', [
            'is_enabled' => 1,
            'attachments_uploads_path' => 'uploads/myshowcase',
            'showcase_url' => $db->escape_string($mybb->settings['bburl'] . '/showcase.php'),
        ]);
        @mkdir(MYBB_ROOT . 'uploads/myshowcase', 0777, true);
        $patchTypes = [
            'bps' => ['BPS Patch', 'application/octet-stream'],
            'ips' => ['IPS Patch', 'application/octet-stream'],
            'ups' => ['UPS Patch', 'application/octet-stream'],
            'xdelta' => ['XDelta Patch', 'application/octet-stream'],
            'ppf' => ['PPF Patch', 'application/octet-stream'],
        ];
        foreach ($patchTypes as $ext => [$label, $mime]) {
            if (!$db->fetch_field($db->simple_select('attachtypes', 'atid', "extension='" . $db->escape_string($ext) . "'"), 'atid')) {
                $db->insert_query('attachtypes', [
                    'name' => $label,
                    'mimetype' => $mime,
                    'extension' => $ext,
                    'maxsize' => 51200,
                    'icon' => 'images/attachtypes/unknown.png',
                    'enabled' => 1,
                    'forcedownload' => 1,
                    'groups' => '-1',
                    'forums' => '-1',
                    'avatarfile' => 0,
                ]);
            }
        }
        $sidList = [];
        $query = $db->simple_select('myshowcase_config', 'showcase_id');
        while ($row = $db->fetch_array($query)) {
            $sidList[] = (int)$row['showcase_id'];
        }
        $list = implode(',', $sidList);
        if ($list !== '') {
            foreach (['jpg', 'jpeg', 'png', 'gif', 'webp', 'bps', 'ips', 'ups', 'xdelta', 'ppf'] as $ext) {
                $db->update_query('attachtypes', ['myshowcase_ids' => $list, 'maxsize' => 51200, 'enabled' => 1, 'groups' => '-1'], "extension='{$ext}'");
            }
        }
        $db->delete_query('myshowcase_permissions');
        foreach ([1 => $view, 2 => $member, 3 => $member, 4 => $member] as $groupId => $columns) {
            $row = ['showcase_id' => 0, 'group_id' => $groupId];
            foreach (TABLES_DATA['myshowcase_permissions'] as $column => $definition) {
                if (!is_array($definition) || !isset($definition['type']) || !empty($definition['auto_increment']) ||
                    in_array($column, ['showcase_id', 'group_id', 'moderator_id', 'user_id'], true)) {
                    continue;
                }
                $row[$column] = in_array($column, $columns, true) ? 1 : 0;
            }
            $db->insert_query('myshowcase_permissions', $row);
        }
        $rebuild();
        $out(['ok' => true]);
        break;
    case 'enable-external-import':
        $db->update_query('settings', ['value' => '1'], "name='myshowcase_import_external_files'");
        rebuild_settings();
        $out(['ok' => true]);
        break;
    case 'import-entries':
        $xmlPath = (string)($argv[2] ?? '');
        $route = (string)($argv[3] ?? 'roms');
        if (!is_file($xmlPath)) {
            $out(['error' => 'xml missing', 'path' => $xmlPath]);
            exit(1);
        }
        $showcaseId = (int)$db->fetch_field(
            $db->simple_select('myshowcase_config', 'showcase_id', "route_identifier='" . $db->escape_string($route) . "'"),
            'showcase_id'
        );
        if ($showcaseId <= 0) {
            $out(['error' => 'showcase missing']);
            exit(1);
        }
        $admin = $db->fetch_array($db->simple_select('users', '*', 'uid=1'));
        $mybb->user = $admin ?: ['uid' => 1, 'username' => 'admin', 'usergroup' => 4, 'additionalgroups' => '', 'displaygroup' => 4];
        $showcase = (new BuildShowcase())->getShowcase($showcaseId);
        $showcase->users_manager->addUser($mybb->user);
        global $PL;
        if (!$PL instanceof \PluginLibrary) {
            require_once MYBB_ROOT . 'inc/plugins/pluginlibrary.php';
        }
        $xml = (string)file_get_contents($xmlPath);
        $importer = new EntriesImporter($showcase);
        $report = $importer->run($xml, new XmlFile($PL), basename($xmlPath), false);
        $out($report->toArray());
        break;
    case 'apply-is-curated-policy':
        $collectionId = (int)$db->fetch_field(
            $db->simple_select('myshowcase_collections', 'collection_id', "name='ROM hacks'"),
            'collection_id'
        );
        if ($collectionId > 0) {
            $db->update_query(
                'myshowcase_fields',
                ['allowed_groups_fill' => '3,4'],
                "collection_id='{$collectionId}' AND field_key='is_curated'"
            );
            $rebuild();
        }
        $out(['ok' => true, 'collection_id' => $collectionId]);
        break;
    case 'feature-flags':
        $collectionId = (int)($argv[2] ?? 0);
        $flags = (string)($argv[3] ?? '');
        $db->update_query('myshowcase_collections', ['feature_flags' => $db->escape_string($flags)], "collection_id='{$collectionId}'");
        $rebuild();
        $out(['ok' => true]);
        break;
    case 'collection-id':
        $route = (string)($argv[2] ?? 'roms');
        $collectionId = (int)$db->fetch_field(
            $db->simple_select('myshowcase_config', 'collection_id', "route_identifier='" . $db->escape_string($route) . "'"),
            'collection_id'
        );
        $out(['collection_id' => $collectionId]);
        break;
    default:
        fwrite(STDERR, "unknown command\n");
        exit(1);
}