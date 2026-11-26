<?php

declare(strict_types=1);

/**
 * Process synchronization for folder concurrency harness (test-only include).
 */

/** @return array<string, mixed> */
function concurrency_read_state(string $path): array
{
    if (!is_file($path)) {
        return [];
    }

    $decoded = json_decode((string)file_get_contents($path), true);

    return is_array($decoded) ? $decoded : [];
}

/** @param array<string, mixed> $state */
function concurrency_write_state(string $path, array $state): void
{
    file_put_contents($path, json_encode($state, JSON_UNESCAPED_SLASHES));
}

function concurrency_state_dir(string $statePath): string
{
    $dir = dirname($statePath) . '/concurrency';

    if (!is_dir($dir)) {
        mkdir($dir, 0o777, true);
    }

    return $dir;
}

function concurrency_operation_barrier(string $statePath, int $worker, int $workers = 2, int $timeoutSeconds = 45): void
{
    $dir = concurrency_state_dir($statePath);
    $syncFile = $dir . '/operation-sync.json';
    $deadline = time() + $timeoutSeconds;

    while (time() <= $deadline) {
        $handle = fopen($syncFile, 'c+');

        if ($handle === false) {
            throw new RuntimeException('Cannot open concurrency sync file.');
        }

        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            usleep(5000);
            continue;
        }

        $raw = stream_get_contents($handle);
        $data = is_string($raw) && $raw !== '' ? (json_decode($raw, true) ?: []) : [];
        $data['ready'] ??= [];
        $data['ready'][(string)$worker] = true;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($data, JSON_UNESCAPED_SLASHES));
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        if (count($data['ready']) >= $workers) {
            return;
        }

        usleep(15000);
    }

    throw new RuntimeException('Concurrency operation barrier timed out.');
}

/** @param array<string, mixed> $outcome */
function concurrency_write_worker_outcome(string $statePath, int $worker, array $outcome): void
{
    $dir = concurrency_state_dir($statePath);
    $path = $dir . '/worker-' . $worker . '.json';
    file_put_contents($path, json_encode($outcome, JSON_UNESCAPED_SLASHES));
}

/** @return array{0: array<string, mixed>, 1: array<string, mixed>}|null */
function concurrency_read_worker_outcomes(string $statePath): ?array
{
    $dir = concurrency_state_dir($statePath);
    $a = $dir . '/worker-0.json';
    $b = $dir . '/worker-1.json';

    if (!is_file($a) || !is_file($b)) {
        return null;
    }

    $left = json_decode((string)file_get_contents($a), true);
    $right = json_decode((string)file_get_contents($b), true);

    if (!is_array($left) || !is_array($right)) {
        return null;
    }

    return [$left, $right];
}

function concurrency_bootstrap_enter(string $boardCwd): void
{
    $path = sys_get_temp_dir() . '/myshowcase-bootstrap-' . md5($boardCwd) . '.lock';
    $handle = fopen($path, 'c+');

    if ($handle === false || !flock($handle, LOCK_EX)) {
        throw new RuntimeException('Concurrency bootstrap lock could not be acquired.');
    }

    $GLOBALS['_conc_bootstrap_fp'] = $handle;
}

function concurrency_bootstrap_exit(): void
{
    $handle = $GLOBALS['_conc_bootstrap_fp'] ?? null;

    if (is_resource($handle)) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    unset($GLOBALS['_conc_bootstrap_fp']);
}

/** @param DB_SQLite|object $db */
function concurrency_configure_sqlite_connection(object $db): void
{
    if (!str_contains(strtolower((string)($db->type ?? '')), 'sqlite')) {
        return;
    }

    if (!isset($db->db)) {
        return;
    }

    $inner = $db->db;

    if ($inner instanceof PDO) {
        $inner->exec('PRAGMA busy_timeout=60000');
    } elseif (is_object($inner) && method_exists($inner, 'exec')) {
        $inner->exec('PRAGMA busy_timeout=60000');
    }

    concurrency_close_sqlite_statements($db);
}

/** @param DB_SQLite|object $db */
function concurrency_close_sqlite_statements(object $db): void
{
    if (!isset($db->query_objects) || !is_array($db->query_objects)) {
        return;
    }

    foreach ($db->query_objects as $query) {
        if ($query instanceof PDOStatement) {
            $query->closeCursor();
        }
    }

    $db->query_objects = [];
}

/**
 * Read PRAGMA values on a throwaway PDO handle so the worker MyBB connection keeps no open statements.
 *
 * @return array{journal_mode: string, busy_timeout_ms: int}
 */
function concurrency_probe_sqlite_database_file(string $boardCwd): array
{
    $path = rtrim($boardCwd, '/') . '/inc/board.db';

    if (!is_file($path)) {
        throw new RuntimeException('SQLite board database missing: ' . $path);
    }

    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $busy = (int)$pdo->query('PRAGMA busy_timeout')->fetchColumn();
    $journal = (string)$pdo->query('PRAGMA journal_mode')->fetchColumn();

    return ['journal_mode' => $journal, 'busy_timeout_ms' => $busy];
}

/** @return array{journal_mode: string, busy_timeout_ms: int} */
function concurrency_sqlite_worker_status(object $db): array
{
    if (!isset($db->db)) {
        throw new RuntimeException('SQLite worker database wrapper missing.');
    }

    $inner = $db->db;
    $pdo = $inner instanceof PDO ? $inner : null;

    if ($pdo === null && is_object($inner)) {
        $property = new ReflectionProperty($inner::class, 'db');
        $property->setAccessible(true);
        $candidate = $property->getValue($inner);
        $pdo = $candidate instanceof PDO ? $candidate : null;
    }

    if (!$pdo instanceof PDO) {
        throw new RuntimeException('SQLite worker PDO missing.');
    }

    return [
        'journal_mode' => (string)$pdo->query('PRAGMA journal_mode')->fetchColumn(),
        'busy_timeout_ms' => (int)$pdo->query('PRAGMA busy_timeout')->fetchColumn(),
    ];
}

function concurrency_assert_sqlite_worker_ready(object $db, string $boardCwd): void
{
    concurrency_configure_sqlite_connection($db);
    $status = concurrency_sqlite_worker_status($db);

    if ($status['busy_timeout_ms'] < 1000) {
        throw new RuntimeException('SQLite busy_timeout not configured on worker connection (got ' . $status['busy_timeout_ms'] . ').');
    }

    if ($status['journal_mode'] !== '' && !str_contains(strtolower($status['journal_mode']), 'wal')) {
        throw new RuntimeException('SQLite journal_mode is not WAL on worker connection (got ' . $status['journal_mode'] . ').');
    }
}

/** @param array<string, mixed> $base @param array<string, mixed> $patch */
function concurrency_patch_outcome(array $base, array $patch): array
{
    return array_replace($base, $patch);
}

/** @return array<string, mixed> */
function concurrency_driver_metadata(object $db): array
{
  return [
    'driver_type' => (string)($db->type ?? ''),
    'driver_class' => $db::class,
  ];
}

/** @param array<string, mixed> $outcome */
function concurrency_attach_exception(array &$outcome, Throwable $exception, object $db): void
{
    $outcome['ok'] = false;
    $outcome['error'] = $exception->getMessage();
    $outcome['error_class'] = $exception::class;
    $outcome['sqlstate'] = method_exists($exception, 'getCode') ? (string)$exception->getCode() : '';
    $outcome['driver'] = concurrency_driver_metadata($db);
    $outcome['stage'] = $outcome['stage'] ?? 'operation';

    if (str_contains(strtolower((string)($db->type ?? '')), 'sqlite') && isset($db->db)) {
        $pdo = $db->db instanceof PDO ? $db->db : null;

        if ($pdo instanceof PDO) {
            $info = $pdo->errorInfo();
            $outcome['sqlite'] = array_merge($outcome['sqlite'] ?? [], [
                'pdo_error_code' => (string)($info[1] ?? ''),
                'pdo_error_message' => (string)($info[2] ?? ''),
            ]);
        }
    }

    $targetUid = (int)($outcome['target_uid'] ?? 0);

    if ($targetUid > 0) {
        try {
            $outcome['post_failure_db'] = concurrency_contention_db_snapshot(
                $db,
                $targetUid,
                (int)($outcome['gallery_id'] ?? 0)
            );
        } catch (Throwable) {
            $outcome['post_failure_db'] = ['snapshot_error' => true];
        }
    }
}

function concurrency_race_gate_file(string $statePath, string $phase): string
{
    $normalized = $phase === '' || $phase === 'full' ? 'a' : $phase;

    return concurrency_state_dir($statePath) . '/account-race-gate-' . $normalized . '.json';
}

/** @return array<string, mixed> */
function concurrency_race_gate_load(string $statePath, string $phase = 'a'): array
{
    $gate = concurrency_race_gate_file($statePath, $phase);

    if (!is_file($gate)) {
        return [];
    }

    $decoded = json_decode((string)file_get_contents($gate), true);

    return is_array($decoded) ? $decoded : [];
}

/**
 * @param callable(array<string, mixed>):void $mutator
 */
function concurrency_race_gate_mutate(string $statePath, string $phase, callable $mutator): array
{
    $gate = concurrency_race_gate_file($statePath, $phase);
    $handle = fopen($gate, 'c+');

    if ($handle === false) {
        throw new RuntimeException('Cannot open account race gate file.');
    }

    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        throw new RuntimeException('Cannot lock account race gate file.');
    }

    $raw = stream_get_contents($handle);
    $data = is_string($raw) && $raw !== '' ? (json_decode($raw, true) ?: []) : [];
    $mutator($data);
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($data, JSON_UNESCAPED_SLASHES));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    return $data;
}

/** @param array<string, mixed> $data */
function concurrency_race_gate_store(string $statePath, array $data, string $phase = 'a'): void
{
    concurrency_race_gate_mutate($statePath, $phase, static function (array &$gate) use ($data): void {
        $gate = $data;
    });
}

/** @param array<string, mixed> $event */
function concurrency_race_log_event(string $statePath, array $event, string $phase = 'a'): void
{
    $normalized = $phase === '' || $phase === 'full' ? 'a' : $phase;
    $path = concurrency_state_dir($statePath) . '/race-events-' . $normalized . '.jsonl';
    $event['ts'] = microtime(true);
    $event['phase'] = $normalized;
    file_put_contents($path, json_encode($event, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
}

function concurrency_contention_log(string $statePath, string $phase, string $event, array $extra = []): void
{
    concurrency_race_log_event($statePath, array_merge(['event' => $event, 'kind' => 'lock_contention'], $extra), $phase);
}

function concurrency_contention_signal_config_lock_held(
    string $statePath,
    string $phase,
    int $showcaseId,
    bool $settingsReadable,
): void {
    concurrency_race_gate_mutate($statePath, $phase, static function (array &$data) use ($showcaseId, $settingsReadable): void {
        $data['transaction_acquired'] = true;
        $data['config_lock_held'] = true;
        $data['settings_read_after_config_lock'] = $settingsReadable;
        $data['showcase_id'] = $showcaseId;
    });
    concurrency_contention_log($statePath, $phase, 'transaction_acquired', ['showcase_id' => $showcaseId]);
    concurrency_contention_log($statePath, $phase, 'showcase_config_lock_acquired', [
        'showcase_id' => $showcaseId,
        'owns_transaction' => true,
        'settings_readable' => $settingsReadable,
    ]);
}

function concurrency_contention_hold_until_competitor_dispatch(string $statePath, string $phase): void
{
    $deadline = microtime(true) + 60.0;

    while (microtime(true) < $deadline) {
        $data = concurrency_race_gate_load($statePath, $phase);

        if (!empty($data['competitor_dispatched'])) {
            concurrency_contention_log($statePath, $phase, 'competitor_dispatched_while_config_lock_held');
            concurrency_race_gate_mutate($statePath, $phase, static function (array &$gate): void {
                $gate['lock_hold_release'] = true;
            });
            concurrency_contention_log($statePath, $phase, 'config_lock_hold_released_continuing');

            return;
        }

        usleep(2000);
    }

    throw new RuntimeException('Config lock hold timed out before competing account operation dispatched.');
}

/**
 * @param 'concurrent'|'delete_first'|'folder_first'|'overlap_delete_active'|'overlap_folder_active'|'contention_config_lock' $order
 */
function concurrency_account_race_wait(string $statePath, int $worker, string $order, string $phase = 'a'): void
{
    if ($order === '' || $order === 'concurrent') {
        return;
    }

    $mustWait = match (true) {
        $order === 'delete_first' && $worker === 1 => true,
        $order === 'folder_first' && $worker === 0 => true,
        $order === 'overlap_delete_active' && $worker === 1 => true,
        $order === 'overlap_folder_active' && $worker === 0 => true,
        $order === 'contention_config_lock' && $worker === 0 => true,
        default => false,
    };

    if (!$mustWait) {
        return;
    }

    $deadline = time() + 60;

    while (time() <= $deadline) {
        $data = concurrency_race_gate_load($statePath, $phase);

        if ($order === 'delete_first' && $worker === 1 && !empty($data['delete_done'])) {
            concurrency_race_log_event($statePath, ['worker' => $worker, 'event' => 'sequential_wait_release', 'order' => $order, 'flag' => 'delete_done'], $phase);

            return;
        }

        if ($order === 'folder_first' && $worker === 0 && !empty($data['folder_done'])) {
            concurrency_race_log_event($statePath, ['worker' => $worker, 'event' => 'sequential_wait_release', 'order' => $order, 'flag' => 'folder_done'], $phase);

            return;
        }

        if ($order === 'overlap_delete_active' && $worker === 1 && !empty($data['delete_in_progress']) && empty($data['delete_done'])) {
            concurrency_race_log_event($statePath, ['worker' => $worker, 'event' => 'overlap_proceed_while_delete_active', 'order' => $order], $phase);

            return;
        }

        if ($order === 'overlap_folder_active' && $worker === 0 && !empty($data['folder_in_progress']) && empty($data['folder_done'])) {
            concurrency_race_log_event($statePath, ['worker' => $worker, 'event' => 'overlap_proceed_while_folder_active', 'order' => $order], $phase);

            return;
        }

        if ($order === 'contention_config_lock' && $worker === 0 && !empty($data['config_lock_held'])) {
            concurrency_race_gate_mutate($statePath, $phase, static function (array &$gate) use ($worker): void {
                $gate['competitor_dispatched'] = true;
                $gate['competitor_worker'] = $worker;
            });
            concurrency_race_log_event($statePath, ['worker' => $worker, 'event' => 'competitor_dispatched_after_config_lock', 'order' => $order], $phase);

            return;
        }

        usleep(5_000);
    }

    throw new RuntimeException("Account race wait timed out (order={$order}, worker={$worker}).");
}

/** @param non-empty-string $mark */
function concurrency_account_race_mark(string $statePath, int $worker, string $mark, string $phase = 'a'): void
{
    $data = concurrency_race_gate_mutate($statePath, $phase, static function (array &$gate) use ($mark): void {
        match ($mark) {
            'delete_in_progress' => $gate['delete_in_progress'] = true,
            'delete_done' => $gate['delete_done'] = true,
            'folder_in_progress' => $gate['folder_in_progress'] = true,
            'folder_done' => $gate['folder_done'] = true,
            default => null,
        };
    });
    concurrency_race_log_event($statePath, ['worker' => $worker, 'event' => $mark, 'order' => (string)($data['race_order'] ?? '')], $phase);
}

/**
 * @return array<string, mixed>
 */
function concurrency_contention_db_snapshot(object $db, int $uid, int $gallery = 0): array
{
    $snapshot = [
        'user_row_count' => (int)$db->fetch_field($db->simple_select('users', 'COUNT(uid) AS c', "uid='{$uid}'"), 'c'),
        'owned_folder_count' => (int)$db->fetch_field($db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "user_id='{$uid}'"), 'c'),
        'membership_count' => (int)$db->fetch_field(
            $db->simple_select(
                'myshowcase_folder_entries',
                'COUNT(folder_entry_id) AS c',
                "folder_id IN (SELECT folder_id FROM {$db->table_prefix}myshowcase_folders WHERE user_id='{$uid}')"
            ),
            'c'
        ),
        'dangling_membership_count' => concurrency_count_dangling_folder_memberships($db, $uid),
    ];

    if ($gallery > 0) {
        $snapshot['gallery_folder_count'] = (int)$db->fetch_field(
            $db->simple_select('myshowcase_folders', 'COUNT(folder_id) AS c', "showcase_id='{$gallery}' AND user_id='{$uid}'"),
            'c'
        );
    }

    if (str_contains(strtolower((string)($db->type ?? '')), 'sqlite') && isset($db->db) && $db->db instanceof PDO) {
        $snapshot['sqlite_extended_code'] = (string)($db->db->errorInfo()[1] ?? '');
    }

    return $snapshot;
}

function concurrency_count_dangling_folder_memberships(object $db, int $userId = 0): int
{
    $table = 'myshowcase_folder_entries fe LEFT JOIN ' . $db->table_prefix . 'myshowcase_folders f ON f.folder_id=fe.folder_id';
    $where = 'f.folder_id IS NULL';

    if ($userId > 0) {
        $where .= " OR f.user_id='{$userId}'";
    }

    return (int)$db->fetch_field($db->simple_select($table, 'COUNT(fe.folder_entry_id) AS c', $where), 'c');
}

/** @return list<array<string, mixed>> */
/**
 * @return array<string, mixed>
 */
function concurrency_sqlite_independent_snapshot(string $boardCwd, string $tablePrefix, int $uid, int $gallery = 0): array
{
    $path = rtrim($boardCwd, '/') . '/inc/board.db';
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $p = $tablePrefix;
    $uidSql = (int)$uid;
    $snapshot = [
        'user_row_count' => (int)$pdo->query("SELECT COUNT(*) FROM {$p}users WHERE uid={$uidSql}")->fetchColumn(),
        'owned_folder_count' => (int)$pdo->query("SELECT COUNT(*) FROM {$p}myshowcase_folders WHERE user_id={$uidSql}")->fetchColumn(),
        'dangling_membership_count' => (int)$pdo->query(
            "SELECT COUNT(*) FROM {$p}myshowcase_folder_entries fe
             LEFT JOIN {$p}myshowcase_folders f ON f.folder_id=fe.folder_id
             WHERE f.folder_id IS NULL OR f.user_id={$uidSql}"
        )->fetchColumn(),
        'journal_mode' => (string)$pdo->query('PRAGMA journal_mode')->fetchColumn(),
        'busy_timeout_ms' => (int)$pdo->query('PRAGMA busy_timeout')->fetchColumn(),
    ];

    if ($gallery > 0) {
        $gallerySql = (int)$gallery;
        $snapshot['gallery_folder_count'] = (int)$pdo->query(
            "SELECT COUNT(*) FROM {$p}myshowcase_folders WHERE showcase_id={$gallerySql} AND user_id={$uidSql}"
        )->fetchColumn();
    }

    return $snapshot;
}

/** @return list<array<string, mixed>> */
function concurrency_read_race_events(string $statePath): array
{
    $path = concurrency_state_dir($statePath) . '/race-events.jsonl';

    if (!is_file($path)) {
        return [];
    }

    $events = [];

    foreach (explode("\n", (string)file_get_contents($path)) as $line) {
        $line = trim($line);

        if ($line === '') {
            continue;
        }

        $decoded = json_decode($line, true);

        if (is_array($decoded)) {
            $events[] = $decoded;
        }
    }

    return $events;
}

function concurrency_reset_worker_outcomes(string $statePath): void
{
    $dir = concurrency_state_dir($statePath);

    foreach (glob($dir . '/worker-*.json') ?: [] as $file) {
        unlink($file);
    }

    $sync = $dir . '/operation-sync.json';

    if (is_file($sync)) {
        unlink($sync);
    }

    foreach (glob($dir . '/account-race-gate-*.json') ?: [] as $race) {
        unlink($race);
    }

    foreach (glob($dir . '/race-events-*.jsonl') ?: [] as $events) {
        unlink($events);
    }
}