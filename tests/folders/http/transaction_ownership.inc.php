<?php

declare(strict_types=1);

use MyShowcase\Enum\FolderVisibilities;
use MyShowcase\Repository\FoldersRepository;
use MyShowcase\Service\SchemaManager;
use MyShowcase\Util\BuildShowcase;

/**
 * Connection-level folder transaction ownership (R11 sentinel-write tests).
 *
 * @param callable(bool, string): void $check
 */

$txnIndependentFolderName = static function (int $folderId) use ($db): ?string {
    if (str_contains(strtolower((string)$db->type), 'sqlite')) {
        $path = MYBB_ROOT . 'inc/board.db';
        $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $stmt = $pdo->prepare('SELECT name FROM ' . $db->table_prefix . 'myshowcase_folders WHERE folder_id = ?');
        $stmt->execute([$folderId]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? (string)($row['name'] ?? '') : null;
    }

    global $config;
    $prefix = $db->table_prefix;
    $table = $prefix . 'myshowcase_folders';
    $engine = SchemaManager::engine();

    if ($engine === SchemaManager::ENGINE_MYSQL) {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s', $config['database']['hostname'], $config['database']['port'] ?? 3306, $config['database']['database']),
            $config['database']['username'],
            $config['database']['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    } else {
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['database']['hostname'], $config['database']['port'] ?? 5432, $config['database']['database']),
            $config['database']['username'],
            $config['database']['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    $stmt = $pdo->prepare("SELECT name FROM {$table} WHERE folder_id = ?");
    $stmt->execute([$folderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? (string)($row['name'] ?? '') : null;
};

$showcaseEntity = (new BuildShowcase())->getShowcase($gallery)->context->showcase;
$primaryRepo = $mg->foldersRepository();
$sentinelFolder = (int)$mg->createFolder($memberUid, 'Txn sentinel base', '', FolderVisibilities::Public);
$check($sentinelFolder > 0, 'r11 sentinel folder created');

$baselineName = (string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'name', "folder_id='{$sentinelFolder}'"),
    'name'
);

// A — same repository nested acquisition (re-asserted with sentinel context)
$primaryRepo->begin();
$nestedRejected = false;

try {
    $primaryRepo->begin();
} catch (RuntimeException) {
    $nestedRejected = true;
}

$primaryRepo->rollback();
$check($nestedRejected, 'r11 A nested acquisition refused on same repository');

// B — separate FoldersRepository instances, shared connection
$secondRepo = new FoldersRepository($db, $showcaseEntity);
$primaryRepo->begin();
$primaryRepo->lockShowcaseConfig($gallery);
$db->update_query('myshowcase_folders', ['name' => 'SENTINEL_CONN_B'], "folder_id='{$sentinelFolder}'");
$uncommitted = (string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'name', "folder_id='{$sentinelFolder}'"),
    'name'
);
$check($uncommitted === 'SENTINEL_CONN_B', 'r11 B sentinel write visible on owning connection');

$secondAcquired = false;

try {
    $secondRepo->begin();
    $secondAcquired = $secondRepo->ownsTransaction();
} catch (RuntimeException) {
    $secondAcquired = false;
}

if ($secondAcquired) {
    $secondRepo->rollback();
}

if ($secondAcquired) {
    $check(false, 'r11 B second repository begin must be refused while first owns connection transaction (gate)');
}

$stillUncommitted = (string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'name', "folder_id='{$sentinelFolder}'"),
    'name'
);
$check($stillUncommitted === 'SENTINEL_CONN_B', 'r11 B original transaction not implicitly ended');
$primaryRepo->rollback();
$postRollback = $txnIndependentFolderName($sentinelFolder);
$check($postRollback === $baselineName, 'r11 B sentinel did not persist after rollback (independent connection)');

// C — folder manager while external transaction active
$outerBegin = match (SchemaManager::engine()) {
    SchemaManager::ENGINE_SQLITE => 'BEGIN IMMEDIATE',
    SchemaManager::ENGINE_PGSQL => 'BEGIN',
    default => 'START TRANSACTION',
};
$db->write_query($outerBegin);
$db->update_query('myshowcase_folders', ['name' => 'SENTINEL_OUTER_C'], "folder_id='{$sentinelFolder}'");
$outerVisible = (string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'name', "folder_id='{$sentinelFolder}'"),
    'name'
);
$check($outerVisible === 'SENTINEL_OUTER_C', 'r11 C outer sentinel write staged');

$managerWhileOuter = (int)$mg->createFolder($memberUid, 'Should not commit over outer');
$db->write_query('ROLLBACK');
$afterOuterRollback = $txnIndependentFolderName($sentinelFolder);
$check($afterOuterRollback === $baselineName, 'r11 C outer rollback removed sentinel (independent connection)');
$extraFolders = (int)$db->fetch_field(
    $db->simple_select(
        'myshowcase_folders',
        'COUNT(folder_id) AS c',
        "showcase_id='{$gallery}' AND user_id='{$memberUid}' AND name='Should not commit over outer'"
    ),
    'c'
);
$check($extraFolders === 0, 'r11 C manager folder did not survive outer rollback');

// D — successful write then repository rollback
$repoD = $mg->foldersRepository();
$repoD->begin();
$repoD->lockShowcaseConfig($gallery);
$db->update_query('myshowcase_folders', ['name' => 'SENTINEL_ROLLBACK_D'], "folder_id='{$sentinelFolder}'");
$repoD->rollback();
$sameConnD = (string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'name', "folder_id='{$sentinelFolder}'"),
    'name'
);
$indepD = $txnIndependentFolderName($sentinelFolder);
$check($sameConnD === $baselineName && $indepD === $baselineName, 'r11 D write rolled back on connection and independently');

// E — subsequent mutation after rollback
$check($mg->updateFolderMetadata($sentinelFolder, $memberUid, 'After rollback', 'ok', FolderVisibilities::Public), 'r11 E mutation after rollback succeeds');
$afterE = $txnIndependentFolderName($sentinelFolder);
$check($afterE === 'After rollback', 'r11 E committed mutation visible independently');

$db->update_query('myshowcase_folders', ['name' => $baselineName], "folder_id='{$sentinelFolder}'");