<?php
/**
 * Seed fictional ROM-hack releases on a scratch board. Run from the worktree root:
 *   php tests/fixtures/rom-hacks/seed_releases.php <board_root>
 * Or set MYSHOWCASE_BOARD_ROOT.
 */
declare(strict_types=1);

$boardRoot = $argv[1] ?? getenv('MYSHOWCASE_BOARD_ROOT') ?: '';
$boardRoot = rtrim($boardRoot, '/');

if ($boardRoot === '' || !is_dir($boardRoot . '/inc')) {
    fwrite(STDERR, "Usage: php seed_releases.php <board_root>\n");
    exit(2);
}

define('IN_MYBB', 1);
define('NO_ONLINE', 1);

$_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';
$_SERVER['QUERY_STRING'] ??= '';

chdir($boardRoot);
require './inc/init.php';

use MyShowcase\Util\BuildShowcase;

$fixtures = dirname(__FILE__);
$manifestPath = $fixtures . '/releases.json';
$filesDir = $fixtures . '/files';

if (!is_file($manifestPath)) {
    fwrite(STDERR, "Missing {$manifestPath}\n");
    exit(2);
}

/** @var array{releases: list<array<string, mixed>>} $manifest */
$manifest = json_decode((string)file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
$releases = $manifest['releases'] ?? [];

$showcaseId = (int)$db->fetch_field(
    $db->simple_select('myshowcase_config', 'showcase_id', "route_identifier='roms'"),
    'showcase_id'
);

if ($showcaseId <= 0) {
    fwrite(STDERR, "Showcase route roms not found.\n");
    exit(1);
}

$collectionId = (int)$db->fetch_field(
    $db->simple_select('myshowcase_config', 'collection_id', "showcase_id='{$showcaseId}'"),
    'collection_id'
);

$patchFieldId = (int)$db->fetch_field(
    $db->simple_select('myshowcase_fields', 'field_id', "collection_id='{$collectionId}' AND field_key='patch_files'"),
    'field_id'
);
$baseRomFieldId = (int)$db->fetch_field(
    $db->simple_select('myshowcase_fields', 'field_id', "collection_id='{$collectionId}' AND field_key='base_rom'"),
    'field_id'
);

if ($patchFieldId <= 0 || $baseRomFieldId <= 0) {
    fwrite(STDERR, "Collection fields patch_files or base_rom missing.\n");
    exit(1);
}

$createdReleases = 0;
$uploadedFiles = 0;
$errors = [];

$db->delete_query('myshowcase_attachments', "showcase_id='{$showcaseId}' AND release_id>'0'");
$db->delete_query('myshowcase_releases', "showcase_id='{$showcaseId}'");

foreach ($releases as $releaseSpec) {
    $subject = (string)($releaseSpec['subject'] ?? '');
    $version = (string)($releaseSpec['version'] ?? '');
    $entryId = (int)$db->fetch_field(
        $db->simple_select(
            'myshowcase_data' . $showcaseId,
            'entry_id',
            "subject='" . $db->escape_string($subject) . "'"
        ),
        'entry_id'
    );

    if ($entryId <= 0) {
        $errors[] = "Entry not found for subject {$subject}";
        continue;
    }

    $ownerId = (int)$db->fetch_field(
        $db->simple_select('myshowcase_data' . $showcaseId, 'user_id', "entry_id='{$entryId}'"),
        'user_id'
    );
    $owner = $db->fetch_array($db->simple_select('users', '*', "uid='{$ownerId}'"))
        ?: $db->fetch_array($db->simple_select('users', '*', 'uid=1'));
    $mybb->user = $owner;
    $showcase = (new BuildShowcase())->getShowcase($showcaseId);
    $showcase->users_manager->addUser($mybb->user);

    $fileSpecs = $releaseSpec['files'] ?? [];
    $uploads = [];

    foreach ($fileSpecs as $fileSpec) {
        $name = (string)($fileSpec['file'] ?? '');
        $path = $filesDir . '/' . $name;

        if (!is_file($path)) {
            $errors[] = "Missing patch file {$path}";
            continue 2;
        }

        $mime = match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'bps' => 'application/octet-stream',
            'ips' => 'application/octet-stream',
            'ups' => 'application/octet-stream',
            default => 'application/octet-stream',
        };

        $uploads[] = [
            'upload' => [
                'name' => $name,
                'type' => $mime,
                'tmp_name' => $path,
                'error' => 0,
                'size' => (int)filesize($path),
                'local_file' => true,
            ],
            'field_id' => $patchFieldId,
            'target_field_id' => $baseRomFieldId,
            'target_value_id' => (string)($fileSpec['target_value_id'] ?? ''),
            'output_sha1' => (string)($fileSpec['output_sha1'] ?? ''),
            'output_size' => (int)($fileSpec['output_size'] ?? filesize($path)),
            'output_file_name' => (string)($fileSpec['output_file_name'] ?? $name),
        ];
        ++$uploadedFiles;
    }

    if ($uploads === []) {
        continue;
    }

    @mkdir(MYBB_ROOT . 'uploads/myshowcase', 0777, true);

    try {
        $releaseId = $showcase->releases_manager->createForEntry($entryId, [
            'version' => $version,
            'changelog' => (string)($releaseSpec['changelog'] ?? ''),
            'is_draft' => 0,
        ], $uploads);
        ++$createdReleases;

        if (!empty($releaseSpec['is_archived'])) {
            $showcase->releases_manager->archive($releaseId);
        }
    } catch (Throwable $exception) {
        $errors[] = "{$subject} {$version}: " . $exception->getMessage();
    }
}

$summary = [
    'hacks' => count(array_unique(array_column($releases, 'subject'))),
    'releases_created' => $createdReleases,
    'files_uploaded' => $uploadedFiles,
    'errors' => $errors,
];

echo json_encode($summary, JSON_UNESCAPED_SLASHES) . "\n";

exit($errors === [] && $createdReleases === 4 ? 0 : 1);