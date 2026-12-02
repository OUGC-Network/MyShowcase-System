<?php
/**
 * Multiple-instance semantic isolation.
 */

declare(strict_types=1);

define('IN_MYBB', 1);
define('NO_ONLINE', 1);

$_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
$_SERVER['QUERY_STRING'] ??= '';

require './inc/init.php';

if (is_readable(MYBB_ROOT . 'inc/plugins/myshowcase.php')) {
    require_once MYBB_ROOT . 'inc/plugins/myshowcase.php';
}

global $db, $mybb, $cache, $lang;

use MyShowcase\Entity\PermissionEntity;
use MyShowcase\Enum\CacheDataTypes;
use MyShowcase\Enum\Routes;
use MyShowcase\Enum\UserPermissions;
use MyShowcase\Event\Event\EntryDeletedEvent;
use MyShowcase\Repository\PermissionsRepository;
use MyShowcase\Service\CacheManager;
use MyShowcase\Showcase;
use MyShowcase\Util\BuildShowcase;

use const MyShowcase\Plugin\Core\GUEST_GROUP_ID;

$cacheManager = new CacheManager($db, $cache);
foreach ([CacheDataTypes::Config, CacheDataTypes::Permissions, CacheDataTypes::Fields] as $type) {
    $cacheManager->update($type);
}

$showcases = [];
$query = $db->simple_select('myshowcase_config', 'showcase_id,route_identifier', '', ['order_by' => 'showcase_id', 'order_dir' => 'ASC', 'limit' => 2]);
while ($row = $db->fetch_array($query)) {
    $showcases[] = ['id' => (int)$row['showcase_id'], 'route' => (string)$row['route_identifier']];
}
if (count($showcases) < 2) {
    fwrite(STDERR, "need two showcases\n");
    exit(2);
}

[$aCfg, $bCfg] = $showcases;

$seed = static function (int $showcaseId, bool $allow) use ($db): void {
    $db->delete_query('myshowcase_permissions', "showcase_id='{$showcaseId}' AND group_id='" . (int)GUEST_GROUP_ID . "'");
    $row = array_merge(
        PermissionsRepository::defaultValues(),
        [
            'showcase_id' => $showcaseId,
            'group_id' => (int)GUEST_GROUP_ID,
            UserPermissions::EntriesCanPost => $allow ? PermissionEntity::BOOLEAN_TYPE_ALLOW : PermissionEntity::BOOLEAN_TYPE_DISALLOW,
        ]
    );
    $db->insert_query('myshowcase_permissions', $row);
};
$seed($aCfg['id'], true);
$seed($bCfg['id'], false);
$cacheManager->update(CacheDataTypes::Permissions);

$errors = [];

try {
    $_SERVER['REQUEST_URI'] = '/showcase.php/' . $aCfg['route'] . '/';
    $_GET['route_identifier'] = $aCfg['route'];

    $showcaseA = new Showcase($db, $mybb, $cache, $lang, route_identifier: $aCfg['route']);
    $urlA = $showcaseA->routing->url(Routes::Main);
    $permA = $showcaseA->current_user->hasPermission(UserPermissions::EntriesCanPost);
    $fieldsA = $showcaseA->custom_fields_collection;

    $heardA = 0;
    $showcaseA->event_dispatcher->addListener(EntryDeletedEvent::NAME, static function () use (&$heardA): void {
        ++$heardA;
    });

    $showcaseB = $showcaseA->newInstance(route_identifier: $bCfg['route']);
    if ($showcaseB->showcase->route_identifier !== $bCfg['route'] || $showcaseB->showcase->showcase_id !== $bCfg['id']) {
        $errors[] = 'newInstance selected wrong showcase under active route A';
    }

    $heardB = 0;
    $showcaseB->event_dispatcher->addListener(EntryDeletedEvent::NAME, static function () use (&$heardB): void {
        ++$heardB;
    });

    $showcaseC = new Showcase($db, $mybb, $cache, $lang, route_identifier: $bCfg['route']);
    $urlB = $showcaseB->routing->url(Routes::Main);
    $permB = $showcaseB->current_user->hasPermission(UserPermissions::EntriesCanPost);

    $event = new EntryDeletedEvent($aCfg['id'], 1, 0);
    $showcaseA->event_dispatcher->dispatch($event, EntryDeletedEvent::NAME);
    if ($heardA !== 1) {
        $errors[] = 'listener A did not fire exactly once on A dispatch';
    }
    if ($heardB !== 0) {
        $errors[] = 'listener B fired on A dispatch';
    }

    $showcaseB->event_dispatcher->dispatch(new EntryDeletedEvent($bCfg['id'], 1, 0), EntryDeletedEvent::NAME);
    if ($heardB !== 1) {
        $errors[] = 'listener B did not fire exactly once on B dispatch';
    }
    if ($heardA !== 1) {
        $errors[] = 'listener A fired again on B dispatch';
    }

    if ($showcaseA->showcase->showcase_id !== $aCfg['id']) {
        $errors[] = 'A showcase id changed';
    }
    if ($permA !== $showcaseA->current_user->hasPermission(UserPermissions::EntriesCanPost)) {
        $errors[] = 'A permission changed after B';
    }
    if ($permA === $permB) {
        $errors[] = 'A and B share identical entries_can_post outcome';
    }
    if ($fieldsA !== $showcaseA->custom_fields_collection) {
        $errors[] = 'A field collection identity changed';
    }
    if ($showcaseB->custom_fields_collection === $showcaseA->custom_fields_collection) {
        $errors[] = 'shared field collection between instances';
    }
    if (!str_contains($urlA, $aCfg['route']) || !str_contains($urlB, $bCfg['route'])) {
        $errors[] = 'generated URLs not bound to route identifiers';
    }
    if ($showcaseA->entries_repository === $showcaseB->entries_repository) {
        $errors[] = 'shared entries repository';
    }

    $viaBuild = (new BuildShowcase())->getShowcase(routeIdentifier: $aCfg['route']);
    if ($viaBuild->showcase->route_identifier !== $aCfg['route']) {
        $errors[] = 'BuildShowcase route mismatch';
    }

    $ok = $errors === []
        && $showcaseA->event_dispatcher !== $showcaseB->event_dispatcher
        && $showcaseA->routing !== $showcaseB->routing
        && $showcaseB->showcase->showcase_id === $showcaseC->showcase->showcase_id
        && $urlA !== $urlB;

    echo json_encode([
        'ok' => $ok,
        'errors' => $errors,
        'heard_a' => $heardA,
        'heard_b' => $heardB,
        'explicit_route_under_active_request' => $showcaseB->showcase->route_identifier,
    ], JSON_UNESCAPED_SLASHES) . "\n";
    exit($ok ? 0 : 1);
} catch (Throwable $throwable) {
    echo json_encode(['ok' => false, 'error' => $throwable->getMessage(), 'errors' => $errors], JSON_UNESCAPED_SLASHES) . "\n";
    exit(2);
}