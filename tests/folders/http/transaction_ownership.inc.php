<?php

declare(strict_types=1);

use MyShowcase\Enum\FolderVisibilities;
use MyShowcase\Repository\FolderConnectionTransactionCoordinator;
use MyShowcase\Repository\FoldersRepository;
use MyShowcase\Service\FoldersManager;
use MyShowcase\Service\SchemaManager;
use MyShowcase\Tests\Folders\Http\R11AbortingFoldersRepository;
use MyShowcase\Util\BuildShowcase;

require_once __DIR__ . '/r11_folders_repository.php';

/**
 * Connection-level folder transaction ownership (R11, T5-D50 A).
 *
 * @param callable(bool, string): void $check
 */

$independentPdo = static function () use ($db): PDO {
    $engine = SchemaManager::engine();

    if ($engine === SchemaManager::ENGINE_SQLITE) {
        $path = MYBB_ROOT . 'inc/board.db';

        return new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    global $config;
    $host = (string)($config['database']['hostname'] ?? '127.0.0.1');
    $port = (string)($config['database']['port'] ?? '');
    $name = (string)($config['database']['database'] ?? '');
    $user = (string)($config['database']['username'] ?? '');
    $pass = (string)($config['database']['password'] ?? '');

    if (str_contains($host, ':')) {
        [$hostOnly, $portInHost] = explode(':', $host, 2);
        $host = $hostOnly;

        if ($port === '') {
            $port = $portInHost;
        }
    }

    if ($engine === SchemaManager::ENGINE_MYSQL) {
        $envHost = getenv('MYSQL_HOST');
        $envPort = getenv('MYSQL_PORT');

        if ($envHost !== false && $envHost !== '') {
            $host = (string)$envHost;
        }

        if ($envPort !== false && $envPort !== '') {
            $port = (string)$envPort;
        }

        if ($host !== '127.0.0.1') {
            throw new RuntimeException('R11 independent MySQL requires scratch host 127.0.0.1');
        }

        if ($port !== '3307') {
            throw new RuntimeException('R11 independent MySQL requires approved scratch port 3307');
        }

        return new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s', $host, $port, $name),
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    $envHost = getenv('PGHOST');
    $envPort = getenv('PGPORT');

    if ($envHost !== false && $envHost !== '') {
        $host = (string)$envHost;
    }

    if ($envPort !== false && $envPort !== '') {
        $port = (string)$envPort;
    }

    if ($host !== '127.0.0.1') {
        throw new RuntimeException('R11 independent PostgreSQL requires scratch host 127.0.0.1');
    }

    if ($port !== '5433') {
        throw new RuntimeException('R11 independent PostgreSQL requires approved scratch port 5433');
    }

    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $name),
        $user,
        $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
};

$folderNameIndependent = static function (int $folderId) use ($independentPdo, $db): ?string {
    $pdo = $independentPdo();
    $table = $db->table_prefix . 'myshowcase_folders';
    $stmt = $pdo->prepare("SELECT name FROM {$table} WHERE folder_id = ?");
    $stmt->execute([$folderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? (string)($row['name'] ?? '') : null;
};

$folderDescriptionIndependent = static function (int $folderId) use ($independentPdo, $db): ?string {
    $pdo = $independentPdo();
    $table = $db->table_prefix . 'myshowcase_folders';
    $stmt = $pdo->prepare("SELECT description FROM {$table} WHERE folder_id = ?");
    $stmt->execute([$folderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? (string)($row['description'] ?? '') : null;
};

$folderDisplayOrderIndependent = static function (int $folderId) use ($independentPdo, $db): ?int {
    $pdo = $independentPdo();
    $table = $db->table_prefix . 'myshowcase_folders';
    $stmt = $pdo->prepare("SELECT display_order FROM {$table} WHERE folder_id = ?");
    $stmt->execute([$folderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? (int)($row['display_order'] ?? -1) : null;
};

$stagingAbsentIndependent = static function (int $folderId, string $stagingValue) use ($independentPdo, $db): bool {
    $pdo = $independentPdo();
    $table = $db->table_prefix . 'myshowcase_folders';
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE folder_id = ? AND description = ?");
    $stmt->execute([$folderId, $stagingValue]);

    return (int)$stmt->fetchColumn() === 0;
};

$outerBeginSql = static function () use ($db): string {
    return match (SchemaManager::engine()) {
        SchemaManager::ENGINE_SQLITE => 'BEGIN IMMEDIATE',
        SchemaManager::ENGINE_PGSQL => 'BEGIN',
        default => 'START TRANSACTION',
    };
};

$connectionTxnActive = static function () use ($db): ?bool {
    return match (FolderConnectionTransactionCoordinator::connectionTransactionState($db)) {
        FolderConnectionTransactionCoordinator::STATE_IDLE => false,
        FolderConnectionTransactionCoordinator::STATE_ACTIVE => true,
        default => null,
    };
};

$showcaseEntity = (new BuildShowcase())->getShowcase($gallery)->context->showcase;
$primaryRepo = $mg->foldersRepository();
$dbDriverClass = $db::class;
$check($dbDriverClass !== '', 'r11 runtime db driver ' . $dbDriverClass);
$sentinelFolder = (int)$mg->createFolder($memberUid, 'Txn sentinel base', '', FolderVisibilities::Public);
$check($sentinelFolder > 0, 'r11 sentinel folder created');

$baselineName = (string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'name', "folder_id='{$sentinelFolder}'"),
    'name'
);
$baselineDescription = (string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'description', "folder_id='{$sentinelFolder}'"),
    'description'
);

// R11-A — same-instance nested acquisition
$primaryRepo->begin();
$db->update_query('myshowcase_folders', ['name' => 'SENTINEL_A'], "folder_id='{$sentinelFolder}'");
$nestedRejected = false;

try {
    $primaryRepo->begin();
} catch (RuntimeException) {
    $nestedRejected = true;
}

$check($nestedRejected, 'r11 A nested acquisition refused');
$check(FolderConnectionTransactionCoordinator::folderOwnsConnection($db, $primaryRepo), 'r11 A original transaction still owned');
$primaryRepo->rollback();
$check($folderNameIndependent($sentinelFolder) === $baselineName, 'r11 A sentinel absent after rollback (independent)');
$check($mg->updateFolderMetadata($sentinelFolder, $memberUid, 'After A', 'ok', FolderVisibilities::Public), 'r11 A subsequent mutation succeeds');

// R11-B — separate repository instances, same connection
$db->update_query('myshowcase_folders', ['name' => $baselineName], "folder_id='{$sentinelFolder}'");
$secondRepo = new FoldersRepository($db, $showcaseEntity);
$primaryRepo->begin();
$primaryRepo->lockShowcaseConfig($gallery);
$db->update_query('myshowcase_folders', ['name' => 'SENTINEL_B'], "folder_id='{$sentinelFolder}'");
$secondRejected = false;
$secondAcquired = false;

try {
    $secondRepo->begin();
    $secondAcquired = $secondRepo->ownsTransaction();
} catch (RuntimeException) {
    $secondRejected = true;
}

$check($secondRejected, 'r11 B separate repository begin refused');
$check(!$secondAcquired, 'r11 B second repository did not acquire ownership');
$check(FolderConnectionTransactionCoordinator::folderOwnsConnection($db, $primaryRepo), 'r11 B primary still owns connection');
$uncommitted = (string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'name', "folder_id='{$sentinelFolder}'"),
    'name'
);
$check($uncommitted === 'SENTINEL_B', 'r11 B primary transaction not implicitly ended');
$primaryRepo->rollback();
$check($folderNameIndependent($sentinelFolder) === $baselineName, 'r11 B sentinel absent after primary rollback (independent)');

$secondCanAcquire = false;

try {
    $secondRepo->begin();
    $secondRepo->rollback();
    $secondCanAcquire = true;
} catch (RuntimeException) {
    $secondCanAcquire = false;
}

$check($secondCanAcquire, 'r11 B subsequent acquisition succeeds after release');

// R11-C1 — external transaction before first write
$db->update_query(
    'myshowcase_folders',
    ['name' => $baselineName, 'description' => $baselineDescription],
    "folder_id='{$sentinelFolder}'"
);
$db->write_query($outerBeginSql());
$folderRefused = false;

try {
    $created = $mg->createFolder($memberUid, 'Should not survive external', '', FolderVisibilities::Public);
    $folderRefused = $created === false;
} catch (RuntimeException) {
    $folderRefused = true;
}

$exists = (int)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "name='Should not survive external'"),
    'c'
);
$check($folderRefused, 'r11 C1 folder operation refused under empty external transaction');
$check($exists === 0, 'r11 C1 folder mutation did not occur');
$check(!FolderConnectionTransactionCoordinator::folderOwnsConnection($db, $primaryRepo), 'r11 C1 coordinator did not claim external transaction');
$check($folderNameIndependent($sentinelFolder) === $baselineName, 'r11 C1 sentinel name not committed independently during external transaction');
$db->update_query('myshowcase_folders', ['description' => 'C1 staging'], "folder_id='{$sentinelFolder}'");
$check($stagingAbsentIndependent($sentinelFolder, 'C1 staging'), 'r11 C1 staged description not committed independently');
$uncommittedC1 = (string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'description', "folder_id='{$sentinelFolder}'"),
    'description'
);
$check($uncommittedC1 === 'C1 staging', 'r11 C1 external owner retained staged description after refusal');
$check($stagingAbsentIndependent($sentinelFolder, 'C1 staging'), 'r11 C1 staged description still uncommitted independently after refusal');
$db->write_query('ROLLBACK');
$check($stagingAbsentIndependent($sentinelFolder, 'C1 staging'), 'r11 C1 deliberate external rollback removed staged description independently');
$check($folderDescriptionIndependent($sentinelFolder) === $baselineDescription, 'r11 C1 deliberate external rollback restored description independently');
$check($folderNameIndependent($sentinelFolder) === $baselineName, 'r11 C1 deliberate external rollback restored name independently');

// R11-C2 — external transaction with sentinel write
$db->write_query($outerBeginSql());
$db->update_query('myshowcase_folders', ['name' => 'SENTINEL_C2'], "folder_id='{$sentinelFolder}'");
$folderRefused2 = false;

try {
    $created2 = $mg->createFolder($memberUid, 'Blocked by external txn', '', FolderVisibilities::Public);
    $folderRefused2 = $created2 === false;
} catch (RuntimeException) {
    $folderRefused2 = true;
}

$check($folderRefused2, 'r11 C2 folder operation refused with staged external write');
$check(!FolderConnectionTransactionCoordinator::folderOwnsConnection($db, $primaryRepo), 'r11 C2 folder coordinator did not claim external txn');
$stagedC2 = (string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'name', "folder_id='{$sentinelFolder}'"),
    'name'
);
$check($stagedC2 === 'SENTINEL_C2', 'r11 C2 external sentinel still visible on owner connection after refusal');
$check($folderNameIndependent($sentinelFolder) === $baselineName, 'r11 C2 staged sentinel not visible independently before external rollback');
$blockedCount = (int)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "name='Blocked by external txn'"),
    'c'
);
$check($blockedCount === 0, 'r11 C2 attempted folder name absent');
$db->update_query('myshowcase_folders', ['description' => 'C2 follow-up'], "folder_id='{$sentinelFolder}'");
$c2FollowUp = (string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'description', "folder_id='{$sentinelFolder}'"),
    'description'
);
$check($c2FollowUp === 'C2 follow-up', 'r11 C2 external owner still controls transaction after follow-up write');
$check($stagingAbsentIndependent($sentinelFolder, 'C2 follow-up'), 'r11 C2 follow-up description not committed independently before rollback');
$check($folderNameIndependent($sentinelFolder) === $baselineName, 'r11 C2 follow-up not committed independently before rollback');
$db->write_query('ROLLBACK');
$check($folderNameIndependent($sentinelFolder) === $baselineName, 'r11 C2 external rollback removed sentinel (independent)');
$check($folderDescriptionIndependent($sentinelFolder) === $baselineDescription, 'r11 C2 external rollback restored description independently');

// R11-C3 — external owner commits after folder refusal
$db->write_query($outerBeginSql());
$db->update_query('myshowcase_folders', ['name' => 'SENTINEL_C3_COMMIT'], "folder_id='{$sentinelFolder}'");
$folderRefusedC3 = false;

try {
    $created3 = $mg->createFolder($memberUid, 'Still blocked', '', FolderVisibilities::Public);
    $folderRefusedC3 = $created3 === false;
} catch (RuntimeException) {
    $folderRefusedC3 = true;
}

$check($folderRefusedC3, 'r11 C3 folder creation refused');
$check((int)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "name='Still blocked'"),
    'c'
) === 0, 'r11 C3 attempted folder absent');
$check((string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'name', "folder_id='{$sentinelFolder}'"),
    'name'
) === 'SENTINEL_C3_COMMIT', 'r11 C3 external write staged before deliberate commit');
$check($folderNameIndependent($sentinelFolder) === $baselineName, 'r11 C3 staged write not committed independently before external COMMIT');
$check(!FolderConnectionTransactionCoordinator::folderOwnsConnection($db, $primaryRepo), 'r11 C3 coordinator did not claim external transaction');
$db->write_query('COMMIT');
$check($folderNameIndependent($sentinelFolder) === 'SENTINEL_C3_COMMIT', 'r11 C3 external commit persisted sentinel (independent)');
$db->update_query('myshowcase_folders', ['name' => $baselineName], "folder_id='{$sentinelFolder}'");

// R11-D — failure after write inside folder transaction
$db->update_query('myshowcase_folders', ['name' => $baselineName], "folder_id='{$sentinelFolder}'");
$repoD = $mg->foldersRepository();
$publicId = (string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'public_id', "folder_id='{$sentinelFolder}'"),
    'public_id'
);
$repoD->begin();
$repoD->lockShowcaseConfig($gallery);
$db->update_query('myshowcase_folders', ['name' => 'SENTINEL_D_ROLLBACK'], "folder_id='{$sentinelFolder}'");
$writeFailed = false;

try {
    $db->insert_query('myshowcase_folders', [
        'public_id' => $publicId,
        'showcase_id' => $gallery,
        'user_id' => $memberUid,
        'name' => 'dup',
        'description' => '',
        'visibility' => FolderVisibilities::Public,
        'password' => '',
        'display_order' => 99,
        'dateline' => TIME_NOW,
        'update_dateline' => TIME_NOW,
    ]);
} catch (Throwable) {
    $writeFailed = true;
}

if ($writeFailed) {
    $repoD->rollback();
}

$check($writeFailed, 'r11 D controlled write failure after initial mutation');
$check($folderNameIndependent($sentinelFolder) === $baselineName, 'r11 D no partial commit visible independently');
$check($mg->updateFolderMetadata($sentinelFolder, $memberUid, 'After D', 'ok', FolderVisibilities::Public), 'r11 D subsequent mutation succeeds');

// R11-D auto — manager rollback after showcase-lock write without manual repository rollback
$folderCount = (int)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "showcase_id='{$gallery}' AND user_id='{$memberUid}'"),
    'c'
);
$beforeConfig = (string)$db->fetch_field(
    $db->simple_select('myshowcase_config', 'folders_label_plural', "showcase_id='{$gallery}'"),
    'folders_label_plural'
);
$db->update_query('myshowcase_config', ['folders_max_per_user' => $folderCount], "showcase_id='{$gallery}'");
$autoDenied = $mg->createFolder($memberUid, 'R11 D auto limit blocked', '', FolderVisibilities::Public) === false;
$db->update_query('myshowcase_config', ['folders_max_per_user' => 0], "showcase_id='{$gallery}'");
$check($autoDenied, 'r11 D auto manager denied folder after lock write');
$check(!FolderConnectionTransactionCoordinator::connectionHasFolderOwner($db), 'r11 D auto ownership released after failure');
$check((int)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "name='R11 D auto limit blocked'"),
    'c'
) === 0, 'r11 D auto attempted folder absent on owner connection');
$afterConfig = (string)$db->fetch_field(
    $db->simple_select('myshowcase_config', 'folders_label_plural', "showcase_id='{$gallery}'"),
    'folders_label_plural'
);
$check($afterConfig === $beforeConfig, 'r11 D auto showcase config unchanged after rollback');
$independentConfig = static function () use ($independentPdo, $db, $gallery): string {
    $pdo = $independentPdo();
    $table = $db->table_prefix . 'myshowcase_config';
    $stmt = $pdo->prepare("SELECT folders_label_plural FROM {$table} WHERE showcase_id = ?");
    $stmt->execute([$gallery]);

    return (string)($stmt->fetchColumn() ?: '');
};
$check($independentConfig() === $beforeConfig, 'r11 D auto showcase config unchanged independently');
$check($mg->updateFolderMetadata($sentinelFolder, $memberUid, 'After D auto', 'ok', FolderVisibilities::Public), 'r11 D auto subsequent mutation succeeds');

// R11-D auto reorder — manager rollback after first reorder write without manual rollback
$folderReorderB = (int)$mg->createFolder($memberUid, 'R11 D reorder B', '', FolderVisibilities::Public);
$check($folderReorderB > 0, 'r11 D reorder second folder created');
$db->update_query('myshowcase_folders', ['display_order' => 1], "folder_id='{$sentinelFolder}'");
$db->update_query('myshowcase_folders', ['display_order' => 5], "folder_id='{$folderReorderB}'");
$orderA = (int)$folderDisplayOrderIndependent($sentinelFolder);
$orderB = (int)$folderDisplayOrderIndependent($folderReorderB);
$check($orderA !== $orderB, 'r11 D reorder folders have distinct starting display_order');
$abortRepo = new R11AbortingFoldersRepository($db, $showcaseEntity);
$abortRepo->enableReorderAbortOnSecondWrite();
$foldersProperty = (new ReflectionClass(FoldersManager::class))->getProperty('folders');
$foldersProperty->setAccessible(true);
$foldersProperty->setValue($mg, $abortRepo);
$reorderThrew = false;

try {
    $reorderOk = $mg->reorderFolders([$folderReorderB, $sentinelFolder], $memberUid);
    $reorderThrew = $reorderOk === false;
} catch (Throwable) {
    $reorderThrew = true;
}

$check($abortRepo->reorderWritesApplied() === 1, 'r11 D reorder first write applied before controlled failure');
$intendedFirstOrder = 0;
$check($abortRepo->firstReorderDisplayOrder() === $intendedFirstOrder, 'r11 D reorder staged intended display_order before abort');
$check($abortRepo->firstReorderDisplayOrder() !== $orderB, 'r11 D reorder staged display_order differs from original committed value');
$check(
    $abortRepo->firstReorderObservedOnConnection() === $intendedFirstOrder,
    'r11 D reorder owner connection shows staged display_order before rollback'
);

$foldersProperty->setValue($mg, new FoldersRepository($db, $showcaseEntity));
$check($reorderThrew, 'r11 D reorder manager path failed after first write');
$check(!FolderConnectionTransactionCoordinator::connectionHasFolderOwner($db), 'r11 D reorder ownership released after failure');
$check($folderDisplayOrderIndependent($sentinelFolder) === $orderA, 'r11 D reorder first display_order restored independently');
$check($folderDisplayOrderIndependent($folderReorderB) === $orderB, 'r11 D reorder second display_order restored independently');
$check($mg->updateFolderMetadata($sentinelFolder, $memberUid, 'After D reorder', 'ok', FolderVisibilities::Public), 'r11 D reorder subsequent mutation succeeds');

// R11-E — successful commit and reuse
$db->update_query('myshowcase_folders', ['name' => $baselineName], "folder_id='{$sentinelFolder}'");
$repoE = $mg->foldersRepository();
$repoE->begin();
$repoE->lockShowcaseConfig($gallery);
$db->update_query('myshowcase_folders', ['name' => 'SENTINEL_E_COMMIT'], "folder_id='{$sentinelFolder}'");
$repoE->commit();
$check($folderNameIndependent($sentinelFolder) === 'SENTINEL_E_COMMIT', 'r11 E committed visible independently');
$repoF = new FoldersRepository($db, $showcaseEntity);
$reused = false;

try {
    $repoF->begin();
    $repoF->rollback();
    $reused = true;
} catch (RuntimeException) {
    $reused = false;
}

$check($reused, 'r11 E subsequent repository acquires after commit release');
$db->update_query('myshowcase_folders', ['name' => $baselineName], "folder_id='{$sentinelFolder}'");

$check(
    FolderConnectionTransactionCoordinator::connectionTransactionState($db) === FolderConnectionTransactionCoordinator::STATE_IDLE,
    'r11 E known idle connection before reuse probe'
);

// R11-F — owner enforcement and post-refusal connection state
$db->update_query(
    'myshowcase_folders',
    ['name' => $baselineName, 'description' => $baselineDescription],
    "folder_id='{$sentinelFolder}'"
);
$ownerRepo = new FoldersRepository($db, $showcaseEntity);
$intruderRepo = new FoldersRepository($db, $showcaseEntity);
$ownerRepo->begin();
$intruderCommit = false;

try {
    $intruderRepo->commit();
    $intruderCommit = true;
} catch (RuntimeException) {
    $intruderCommit = false;
}

$check(!$intruderCommit, 'r11 F non-owner commit refused');
$intruderRollback = false;

try {
    $intruderRepo->rollback();
    $intruderRollback = true;
} catch (RuntimeException) {
    $intruderRollback = false;
}

$check(!$intruderRollback, 'r11 F non-owner rollback refused');
$check(FolderConnectionTransactionCoordinator::folderOwnsConnection($db, $ownerRepo), 'r11 F owner retained after intruder release attempts');
$ownerRepo->rollback();

$externalStillBlocks = false;
$db->write_query($outerBeginSql());

try {
    $createdF = $mg->createFolder($memberUid, 'R11-F blocked', '', FolderVisibilities::Public);
    $externalStillBlocks = $createdF === false;
} catch (RuntimeException) {
    $externalStillBlocks = true;
}

$check($externalStillBlocks, 'r11 F external transaction still blocks folder acquisition');
$db->update_query('myshowcase_folders', ['description' => 'R11-F external follow-up'], "folder_id='{$sentinelFolder}'");
$externalFollowUp = (string)$db->fetch_field(
    $db->simple_select('myshowcase_folders', 'description', "folder_id='{$sentinelFolder}'"),
    'description'
);
$check($externalFollowUp === 'R11-F external follow-up', 'r11 F external owner retained write after folder refusal');
$check($stagingAbsentIndependent($sentinelFolder, 'R11-F external follow-up'), 'r11 F external follow-up not committed independently before release');
$db->write_query('ROLLBACK');
$check($folderDescriptionIndependent($sentinelFolder) === $baselineDescription, 'r11 F external owner released transaction and restored description');