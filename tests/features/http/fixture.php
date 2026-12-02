<?php
/**
 * Board-side steps of the features suite, run from the board root:  php <this file> <command> [args]
 *
 *   setup <users_file>         users, a moderated group, explicit permissions, attachment types, uploads folder,
 *                              enabled showcases, MyBB error log; writes the generated passwords to <users_file>
 *   grants                     the explicit permissions of setup again (every other permission row is deleted)
 *   clear-permissions          delete every permission row
 *   permission <group> <column> <value>   change one global group permission
 *   media <dir>                test images (jpg, png, gif, webp)
 *   task                       run the MyShowcase task (pruning)
 *   delete-entry <route> <entry_id>   delete an entry the way the pruning task does
 *   delete-user <username>     delete the user and its content, as the ACP does with "delete content"
 *   delete-showcase <route>    delete the showcase as the ACP does
 *   template-set <route> <prefix>  set the template set of the showcase
 *   language-set <route> <prefix>   set the reusable custom language file basename for the showcase
 *   portal-render <route>      render portal_rand_showcase with an entry URL from the main list's helper (the full link, url())
 */

declare(strict_types=1);

define('IN_MYBB', 1);
define('IN_ADMINCP', 1);
define('NO_ONLINE', 1);

// What a forum request (the task runner, the ACP) has and the command line has not.
$_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
$_SERVER['QUERY_STRING'] ??= '';

require './inc/init.php';

$mybb->user = ['uid' => 0, 'usergroup' => 1, 'additionalgroups' => '', 'displaygroup' => 1, 'username' => ''];

use MyShowcase\Enum\CacheDataTypes;
use MyShowcase\Service\CacheManager;
use MyShowcase\Util\BuildShowcase;

use function MyShowcase\Plugin\Functions\showcaseDelete;

use const MyShowcase\Plugin\Core\TABLES_DATA;

$cacheManager = new CacheManager($db, $cache);
$out = static fn(mixed $value) => print(json_encode($value, JSON_UNESCAPED_SLASHES) . "\n");
$command = $argv[1] ?? '';

$boardHttp = static function (string $method, string $path, ?string $cookieJar = null, ?array $post = null): array {
    $base = rtrim(getenv('MYSHOWCASE_BOARD_URL') ?: '', '/');

    if ($base === '') {
        return ['error' => 'MYSHOWCASE_BOARD_URL is not set', 'status' => 0, 'body' => ''];
    }

    $url = str_starts_with($path, 'http') ? $path : $base . $path;
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_HEADER, false);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    if ($cookieJar !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieJar);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieJar);
    }

    if (strtoupper($method) === 'POST' && $post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }

    $body = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => $body];
};

$acpLogin = static function () use ($boardHttp): ?string {
    $user = getenv('MYSHOWCASE_ACP_USER') ?: 'admin';
    $password = getenv('MYSHOWCASE_ACP_PASSWORD') ?: '';

    if ($password === '') {
        return null;
    }

    $jar = tempnam(sys_get_temp_dir(), 'msc-acp-');
    $boardHttp('POST', '/admin/index.php', $jar, [
        'username' => $user,
        'password' => $password,
        'do' => 'login',
    ]);
    $boardHttp('GET', '/admin/index.php?module=home-dashboard', $jar);

    return is_file($jar) ? $jar : null;
};

$showcaseId = static function (string $route) use ($db): int {
    return (int)$db->fetch_field($db->simple_select('myshowcase_config', 'showcase_id', "route_identifier='{$db->escape_string($route)}'"), 'showcase_id');
};

$rebuild = static function () use ($cacheManager): void {
    foreach ([CacheDataTypes::Config, CacheDataTypes::Permissions, CacheDataTypes::AttachmentTypes, CacheDataTypes::Fields, CacheDataTypes::FieldData] as $type) {
        $cacheManager->update($type);
    }
};

// Every permission set explicitly: the column defaults are not relied on.
$applyGrants = static function (int $moderatedGroup) use ($db): void {
    $view = ['main_can_view', 'entries_can_view', 'comments_can_view', 'attachments_can_view', 'attachments_can_download', 'can_search_entries'];
    $member = array_merge($view, ['entries_can_post', 'entries_can_update', 'comments_can_post', 'comments_can_update', 'attachments_can_upload', 'attachments_can_update']);
    $moderator = array_merge($member, [
        'entries_can_view_unapproved', 'entries_can_view_deleted', 'entries_can_open', 'entries_can_close', 'entries_can_sticky',
        'entries_can_unsticky', 'entries_can_approve', 'entries_can_unapprove', 'entries_can_copy', 'entries_can_soft_delete',
        'entries_can_restore', 'entries_can_delete', 'comments_can_view_unapproved', 'comments_can_view_deleted',
        'comments_can_approve', 'comments_can_unapprove', 'comments_can_soft_delete', 'comments_can_restore', 'comments_can_delete',
        'comments_can_post_in_closed_entries', 'attachments_can_view_unapproved', 'can_bypass_moderation',
    ]);
    $grants = [1 => $view, 2 => $member, 3 => $moderator, 4 => $moderator, $moderatedGroup => array_merge($member, ['entries_moderate_new', 'comments_moderate_new'])];

    $db->delete_query('myshowcase_permissions');
    foreach ($grants as $groupId => $columns) {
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

    // JSON-synced showcases are created after setup with is_enabled defaulting to 0 and no uploads path; mirror setup's board defaults.
    $db->update_query('myshowcase_config', [
        'is_enabled' => 1,
        'attachments_uploads_path' => 'uploads/myshowcase',
    ]);
    @mkdir(MYBB_ROOT . 'uploads/myshowcase', 0777, true);

    $showcaseIds = [];
    $query = $db->simple_select('myshowcase_config', 'showcase_id');
    while ($showcase = $db->fetch_array($query)) {
        $showcaseIds[] = (int)$showcase['showcase_id'];
    }
    $showcaseIdList = implode(',', $showcaseIds);
    if ($showcaseIdList !== '') {
        $db->update_query(
            'attachtypes',
            ['myshowcase_ids' => $showcaseIdList, 'maxsize' => 10240],
            "extension IN ('jpg','jpeg','jpe','png','gif','webp')"
        );
        $downloadsId = (int)$db->fetch_field(
            $db->simple_select('myshowcase_config', 'showcase_id', "route_identifier='downloads'"),
            'showcase_id'
        );
        if ($downloadsId > 0) {
            $db->update_query(
                'attachtypes',
                ['maxsize' => 51200, 'myshowcase_ids' => (string)$downloadsId, 'enabled' => 1, 'groups' => '-1'],
                "extension='zip'"
            );
        }
    }
};

$moderatedGroupId = static fn(): int => (int)$db->fetch_field($db->simple_select('usergroups', 'gid', "title='Moderated members'"), 'gid');

switch ($command) {
    case 'grants':
        $applyGrants($moderatedGroupId());
        $rebuild();
        $out(['grants' => 'applied']);
        break;
    case 'clear-permissions':
        $db->delete_query('myshowcase_permissions');
        $rebuild();
        $out(['permissions' => 'cleared']);
        break;
    case 'setup':
        require_once MYBB_ROOT . 'inc/datahandlers/user.php';

        // A group whose new entries and comments wait for approval.
        $moderatedGroup = (int)$db->fetch_field($db->simple_select('usergroups', 'gid', "title='Moderated members'"), 'gid');
        if (!$moderatedGroup) {
            $registered = $db->fetch_array($db->simple_select('usergroups', '*', "gid='2'"));
            $registered = array_filter($registered, 'is_string', ARRAY_FILTER_USE_KEY);
            unset($registered['gid']);
            $registered['title'] = 'Moderated members';
            $registered['type'] = 2;
            $moderatedGroup = (int)$db->insert_query('usergroups', array_map(static fn($v) => $db->escape_string((string)$v), $registered));
            $cache->update_usergroups();
        }

        $users = [];
        foreach (['member1' => 2, 'member2' => 2, 'mod1' => 3, 'modq1' => $moderatedGroup, 'leaver' => 2] as $username => $group) {
            $password = bin2hex(random_bytes(10));
            $existing = get_user_by_username($username);
            if ($existing) {
                $handler = new UserDataHandler('update');
                $handler->set_data(['uid' => (int)$existing['uid'], 'password' => $password, 'password2' => $password, 'usergroup' => $group]);
                $handler->validate_user() && $handler->update_user();
                $uid = (int)$existing['uid'];
            } else {
                $handler = new UserDataHandler('insert');
                $handler->set_data([
                    'username' => $username, 'password' => $password, 'password2' => $password,
                    'email' => "{$username}@example.localhost", 'email2' => "{$username}@example.localhost",
                    'usergroup' => $group, 'regip' => '127.0.0.1',
                ]);
                if (!$handler->validate_user()) {
                    fwrite(STDERR, "{$username}: " . implode('; ', $handler->get_friendly_errors()) . "\n");
                    exit(1);
                }
                $uid = (int)$handler->insert_user()['uid'];
            }
            $users[$username] = ['uid' => $uid, 'group' => $group, 'password' => $password];
        }
        file_put_contents($argv[2], json_encode($users));
        chmod($argv[2], 0600);

        // Every permission set explicitly: the column defaults are not relied on.
        $applyGrants($moderatedGroup);

        // Images for every showcase.
        if (!$db->fetch_field($db->simple_select('attachtypes', 'atid', "extension='webp'"), 'atid')) {
            $db->insert_query('attachtypes', ['name' => 'WebP Image', 'mimetype' => 'image/webp', 'extension' => 'webp', 'maxsize' => 10240,
                'icon' => 'images/attachtypes/image.png', 'enabled' => 1, 'forcedownload' => 0, 'groups' => '-1', 'forums' => '-1', 'avatarfile' => 0]);
        }
        $ids = implode(',', array_keys(iterator_to_array((function () use ($db) {
            $q = $db->simple_select('myshowcase_config', 'showcase_id');
            while ($r = $db->fetch_array($q)) {
                yield (int)$r['showcase_id'] => true;
            }
        })())));
        $db->update_query('attachtypes', ['myshowcase_ids' => $ids, 'maxsize' => 10240], "extension IN ('jpg','jpeg','jpe','png','gif','webp')");

        @mkdir(MYBB_ROOT . 'uploads/myshowcase', 0777, true);
        @mkdir(MYBB_ROOT . 'uploads/avatars', 0777, true);
        $db->update_query('myshowcase_config', [
            'is_enabled' => 1,
            'showcase_url' => $db->escape_string($mybb->settings['bburl'] . '/showcase.php'),
            'attachments_uploads_path' => 'uploads/myshowcase',
        ]);

        $db->update_query('settings', ['value' => 'log'], "name='errorlogmedium'");
        $db->update_query('settings', ['value' => $db->escape_string(MYBB_ROOT . 'error.log')], "name='errorloglocation'");
        $db->update_query('settings', ['value' => E_ALL], "name='errortypemedium'");
        rebuild_settings();

        $rebuild();
        $out(['moderated_group' => $moderatedGroup, 'users' => array_map(static fn(array $u): array => ['uid' => $u['uid'], 'group' => $u['group']], $users)]);
        break;
    case 'permission':
        [, , $groupId, $column, $value] = $argv;
        $db->update_query('myshowcase_permissions', [$db->escape_string($column) => (int)$value], "showcase_id='0' AND group_id='" . (int)$groupId . "'");
        $rebuild();
        $out([$column => (int)$value]);
        break;
    case 'media':
        $dir = $argv[2];
        @mkdir($dir, 0777, true);
        $image = static function (int $w, int $h, array $rgb) {
            $im = imagecreatetruecolor($w, $h);
            imagefill($im, 0, 0, imagecolorallocate($im, ...$rgb));
            imagefilledrectangle($im, (int)($w / 4), (int)($h / 4), (int)($w / 2), (int)($h / 2), imagecolorallocate($im, 255, 255, 255));

            return $im;
        };
        imagejpeg($image(800, 600, [200, 40, 40]), "{$dir}/photo.jpg");
        imagejpeg($image(640, 480, [40, 40, 200]), "{$dir}/second.jpg");
        imagepng($image(600, 400, [40, 160, 40]), "{$dir}/graphic.png");
        imagegif($image(400, 300, [160, 160, 40]), "{$dir}/static.gif");
        // MyBB makes no thumbnail of a WebP image.
        imagewebp($image(640, 480, [40, 160, 160]), "{$dir}/image.webp");
        $out(array_values(array_diff(scandir($dir), ['.', '..'])));
        break;
    case 'task':
        require_once MYBB_ROOT . 'inc/functions_task.php';
        require_once MYBB_ROOT . 'inc/tasks/myshowcase.php';
        task_myshowcase(['tid' => 0, 'title' => 'MyShowcase', 'logging' => 0]);
        $out(['task' => 'run']);
        break;
    case 'delete-entry':
        // What the pruning task does for each old entry, outside a forum request.
        $showcase = (new BuildShowcase())->getShowcase($showcaseId($argv[2]));
        $out(['deleted' => $showcase->entries_manager->deleteEntry((int)$argv[3])]);
        break;
    case 'delete-user':
        require_once MYBB_ROOT . 'inc/datahandlers/user.php';
        $user = get_user_by_username($argv[2]);
        $handler = new UserDataHandler('delete');
        $result = $handler->delete_user([(int)$user['uid']], 1);
        $out(['deleted_users' => $result['deleted_users'] ?? null]);
        break;
    case 'delete-showcase':
        $sid = $showcaseId($argv[2]);
        showcaseDelete($sid);
        $rebuild();
        $out(['deleted_showcase' => $sid]);
        break;
    case 'portal-render':
        // The portal template has no caller in the plugin: render it with the main list's entry URL helper.
        $showcase = (new BuildShowcase())->getShowcase($showcaseId($argv[2]));
        $row = $db->fetch_array($db->simple_select('myshowcase_data' . $showcase->showcase->showcase_id, 'public_id, entry_slug_custom', '', ['limit' => 1]));
        $url = $showcase->routing->url(
            \MyShowcase\Enum\Routes::EntryView,
            ['entry_public_id' => $row['public_id'], 'entry_slug_custom' => $row['entry_slug_custom'] ?: 'x']
        );
        $html = $showcase->render_manager->templateGet('portal_rand_showcase', [
            'theme' => ['borderwidth' => 1, 'tablespace' => 4],
            'entry_data' => ['extra_data' => ['url' => $url]],
            'entryDescription' => 'x', 'userName' => 'x', 'entryViews' => 0, 'entryComments' => 0, 'entryImage' => '',
        ]);
        preg_match('/href="([^"]+)"/', $html, $m);
        $out(['href' => $m[1] ?? '']);
        break;
    case 'template-set':
        $db->update_query('myshowcase_config', ['custom_template_prefix' => $db->escape_string($argv[3])], "showcase_id='" . $showcaseId($argv[2]) . "'");
        $rebuild();
        $out(['custom_template_prefix' => $argv[3]]);
        break;
    case 'language-set':
        $db->update_query('myshowcase_config', ['custom_language_prefix' => $db->escape_string($argv[3])], "showcase_id='" . $showcaseId($argv[2]) . "'");
        $rebuild();
        $out(['custom_language_prefix' => $argv[3]]);
        break;
    case 'collection-feature-flags':
        $collectionId = (int)$argv[2];
        $json = (string)$argv[3];
        $db->update_query(
            'myshowcase_collections',
            ['feature_flags' => $db->escape_string($json)],
            "collection_id='{$collectionId}'"
        );
        $rebuild();
        $out(['collection_id' => $collectionId, 'feature_flags' => $json]);
        break;
    case 'release-create-probe':
        // argv: route entry_id version is_draft output_sha1 require_flag creates_expect success|reject
        $route = (string)$argv[2];
        $entryId = (int)$argv[3];
        $version = (string)$argv[4];
        $isDraft = (int)$argv[5];
        $outputSha1 = (string)$argv[6];
        $expect = (string)($argv[7] ?? 'success');
        $scId = $showcaseId($route);
        $entryRow = $db->fetch_array($db->simple_select(
            'myshowcase_data' . $scId,
            'entry_id, user_id, public_id, post_hash',
            "entry_id='{$entryId}'"
        ));
        if (empty($entryRow['entry_id'])) {
            $out(['error' => 'missing entry', 'expect' => $expect]);
            break;
        }
        $owner = $db->fetch_array($db->simple_select('users', 'uid, username, usergroup, additionalgroups, displaygroup', "uid='" . (int)$entryRow['user_id'] . "'"));
        $mybb->user = $owner ?: ['uid' => (int)$entryRow['user_id'], 'username' => 'owner', 'usergroup' => 2, 'additionalgroups' => '', 'displaygroup' => 2];
        $showcase = (new BuildShowcase())->getShowcase($scId);
        $fileFieldId = 0;
        $targetFieldId = 0;
        $targetValueId = '';
        foreach ($showcase->collection_fields as $fieldId => $def) {
            if (($def['html_type'] ?? '') === 'file' && $fileFieldId === 0) {
                $fileFieldId = (int)$fieldId;
            }
            if (in_array($def['html_type'] ?? '', ['select', 'checkbox', 'radio'], true) && $targetFieldId === 0) {
                $targetFieldId = (int)$fieldId;
                $opt = $db->fetch_array($db->simple_select(
                    'myshowcase_field_data',
                    'value_id',
                    "field_id='{$targetFieldId}'",
                    ['limit' => 1]
                ));
                $targetValueId = (string)($opt['value_id'] ?? '');
            }
        }
        if ($fileFieldId === 0 || $targetFieldId === 0 || $targetValueId === '') {
            $out(['expect' => $expect, 'matched' => $expect !== 'success', 'result' => ['ok' => false, 'message' => 'missing file or target field for probe']]);
            break;
        }
        $mediaPath = (string)($argv[8] ?? '');
        $probeName = 'release-probe-' . preg_replace('/[^a-zA-Z0-9._-]+/', '-', $version) . '.jpg';
        if ($mediaPath === '' || !is_file($mediaPath)) {
            $tmp = tempnam(sys_get_temp_dir(), 'msp');
            file_put_contents($tmp, 'release-probe-bytes');
            $upload = ['name' => $probeName, 'type' => 'image/jpeg', 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize($tmp)];
        } else {
            $tmp = $mediaPath;
            $upload = [
                'name' => $probeName,
                'type' => 'image/jpeg',
                'tmp_name' => $mediaPath,
                'error' => 0,
                'size' => filesize($mediaPath),
                'local_file' => true,
            ];
        }
        $result = ['ok' => false, 'message' => ''];
        try {
            $releaseId = $showcase->releases_manager->createForEntry($entryId, [
                'version' => $version,
                'is_draft' => $isDraft,
            ], [[
                'upload' => $upload,
                'field_id' => $fileFieldId,
                'target_field_id' => $targetFieldId,
                'target_value_id' => $targetValueId,
                'output_sha1' => $outputSha1,
                'output_size' => (int)filesize($tmp),
                'output_file_name' => 'probe.out',
            ]]);
            $result = ['ok' => true, 'release_id' => $releaseId];
        } catch (Throwable $exception) {
            $frames = [];
            foreach ($exception->getTrace() as $index => $frame) {
                if ($index >= 3) {
                    break;
                }
                $frames[] = ($frame['file'] ?? '') . ':' . ($frame['line'] ?? 0);
            }
            $result = [
                'ok' => false,
                'message' => $exception->getMessage(),
                'class' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace_frames' => $frames,
            ];
        } finally {
            if ($mediaPath === '' && isset($tmp)) {
                @unlink($tmp);
            }
        }
        $matched = ($expect === 'success') === $result['ok'];
        $out(['expect' => $expect, 'matched' => $matched, 'result' => $result]);
        break;
    case 'release-download-probe':
        // argv: attachment_id track_downloads(0|1)
        $attachmentId = (int)$argv[2];
        $track = (int)$argv[3];
        $row = $db->fetch_array($db->simple_select(
            'myshowcase_attachments',
            'attachment_id, showcase_id, entry_id, release_id, downloads',
            "attachment_id='{$attachmentId}'"
        ));
        if (empty($row['release_id'])) {
            $out(['error' => 'not a release attachment']);
            break;
        }
        $config = $db->fetch_array($db->simple_select('myshowcase_config', 'collection_id', "showcase_id='" . (int)$row['showcase_id'] . "'"));
        $flags = $track ? '{"releases_enabled":true,"releases_track_downloads":true}' : '{"releases_enabled":true,"releases_track_downloads":false}';
        if (!empty($config['collection_id'])) {
            $db->update_query(
                'myshowcase_collections',
                ['feature_flags' => $db->escape_string($flags)],
                "collection_id='" . (int)$config['collection_id'] . "'"
            );
        }
        $releaseBefore = (int)$db->fetch_field(
            $db->simple_select('myshowcase_releases', 'downloads', "release_id='" . (int)$row['release_id'] . "'"),
            'downloads'
        );
        $showcase = (new BuildShowcase())->getShowcase((int)$row['showcase_id']);
        $showcase->releases_manager->incrementReleaseDownloads(
            (int)$row['release_id'],
            (int)$row['showcase_id'],
            (int)$row['entry_id']
        );
        $releaseAfter = (int)$db->fetch_field(
            $db->simple_select('myshowcase_releases', 'downloads', "release_id='" . (int)$row['release_id'] . "'"),
            'downloads'
        );
        $out([
            'track' => $track,
            'release_before' => $releaseBefore,
            'release_after' => $releaseAfter,
            'incremented' => $releaseAfter === $releaseBefore + ($track ? 1 : 0),
        ]);
        break;
    case 'collection-flags-form-save':
        $collectionId = (int)$argv[2];
        $post = json_decode((string)($argv[3] ?? '{}'), true);
        $post = is_array($post) ? $post : [];
        $row = $db->fetch_array($db->simple_select(
            'myshowcase_collections',
            'feature_flags',
            "collection_id='{$collectionId}'"
        ));
        $encoded = \MyShowcase\Util\FeatureFlags::mergeFormPost(
            $post,
            $row['feature_flags'] ?? null
        );
        $db->update_query(
            'myshowcase_collections',
            ['feature_flags' => $db->escape_string($encoded)],
            "collection_id='{$collectionId}'"
        );
        $rebuild();
        $out([
            'feature_flags' => \MyShowcase\Util\FeatureFlags::forCollection(['feature_flags' => $encoded])->all(),
            'raw' => $encoded,
        ]);
        break;
    case 'acp-collection-edit-render':
        $collectionId = (int)$argv[2];
        $jar = $acpLogin();

        if ($jar === null) {
            $out(['error' => 'acp login unavailable']);
            break;
        }

        $page = $boardHttp('GET', '/admin/index.php?module=myshowcase-fields&action=edit&collection_id=' . $collectionId, $jar);
        @unlink($jar);
        $body = $page['body'];
        $flags = [
            'releases_enabled',
            'releases_allow_drafts',
            'releases_allow_archived',
            'releases_track_downloads',
            'releases_require_output_sha1',
        ];
        $present = [];

        foreach ($flags as $flag) {
            $present[$flag] = str_contains($body, 'feature_flag_' . $flag);
        }

        $out([
            'status' => $page['status'],
            'html_length' => strlen($body),
            'checkboxes' => $present,
            'has_feature_flags_section' => str_contains($body, 'feature_flags'),
        ]);
        break;
    case 'acp-collection-flags-post':
        $collectionId = (int)$argv[2];
        $wanted = json_decode((string)($argv[3] ?? '{}'), true);
        $wanted = is_array($wanted) ? $wanted : [];
        $jar = $acpLogin();

        if ($jar === null) {
            $out(['error' => 'acp login unavailable']);
            break;
        }

        $page = $boardHttp(
            'GET',
            '/admin/index.php?module=myshowcase-fields&action=edit&collection_id=' . $collectionId,
            $jar
        );
        $body = $page['body'];

        if (!preg_match('/name="my_post_key" value="([0-9a-f]{32})"/', $body, $postKeyMatch)
            && !preg_match('/my_post_key\s*=\s*"([0-9a-f]{32})"/', $body, $postKeyMatch)) {
            @unlink($jar);
            $out(['error' => 'post key missing on collection edit page']);
            break;
        }

        $post = ['my_post_key' => $postKeyMatch[1]];

        if (preg_match('/name="name"[^>]*value="([^"]*)"/', $body, $nameMatch)) {
            $post['name'] = html_entity_decode($nameMatch[1], ENT_QUOTES | ENT_HTML5);
        } else {
            $nameRow = $db->fetch_array($db->simple_select(
                'myshowcase_collections',
                'name',
                "collection_id='{$collectionId}'"
            ));
            $post['name'] = (string)($nameRow['name'] ?? '');
        }

        $jsonRow = $db->fetch_array($db->simple_select(
            'myshowcase_collections',
            'json_file',
            "collection_id='{$collectionId}'"
        ));
        $post['json_file'] = (string)($jsonRow['json_file'] ?? '');

        if (preg_match('/<select[^>]*name="json_file"[\s\S]*?<option[^>]*selected[^>]*value="([^"]*)"/', $body, $jsonMatch)) {
            $post['json_file'] = html_entity_decode($jsonMatch[1], ENT_QUOTES | ENT_HTML5);
        } elseif (preg_match('/name="json_file"[^>]*value="([^"]*)"/', $body, $jsonMatch)) {
            $post['json_file'] = html_entity_decode($jsonMatch[1], ENT_QUOTES | ENT_HTML5);
        }

        $flagKeys = [
            'releases_enabled',
            'releases_allow_drafts',
            'releases_allow_archived',
            'releases_track_downloads',
            'releases_require_output_sha1',
        ];

        foreach ($flagKeys as $key) {
            if (!empty($wanted[$key])) {
                $post['feature_flag_' . $key] = '1';
            }
        }

        $response = $boardHttp(
            'POST',
            '/admin/index.php?module=myshowcase-fields&action=edit&collection_id=' . $collectionId,
            $jar,
            $post
        );
        @unlink($jar);
        $row = $db->fetch_array($db->simple_select(
            'myshowcase_collections',
            'feature_flags',
            "collection_id='{$collectionId}'"
        ));
        $encoded = (string)($row['feature_flags'] ?? '');
        $out([
            'post_status' => $response['status'],
            'feature_flags' => \MyShowcase\Util\FeatureFlags::forCollection(['feature_flags' => $encoded])->all(),
        ]);
        break;
    case 'entry-card-probe':
        $route = preg_replace('/[^a-z0-9_\-]/', '', (string)($argv[2] ?? ''));
        $page = $boardHttp('GET', '/showcase.php/' . $route . '/');
        $out([
            'status' => $page['status'],
            'html_length' => strlen($body = $page['body']),
            'body' => $body,
        ]);
        break;
    default:
        fwrite(STDERR, "unknown command\n");
        exit(1);
}
