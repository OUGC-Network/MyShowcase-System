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
}

/**
 * Optional controlled race ordering for account-delete scenarios (test-only).
 *
 * @param 'concurrent'|'delete_first'|'folder_first' $order
 */
function concurrency_account_race_wait(string $statePath, int $worker, string $order): void
{
    if ($order === '' || $order === 'concurrent') {
        return;
    }

    $mustWait = ($order === 'delete_first' && $worker === 1) || ($order === 'folder_first' && $worker === 0);

    if (!$mustWait) {
        return;
    }

    $dir = concurrency_state_dir($statePath);
    $gate = $dir . '/account-race-gate.json';
    $deadline = time() + 60;
    $flag = $order === 'delete_first' ? 'delete_done' : 'folder_done';

    while (time() <= $deadline) {
        $data = is_file($gate) ? json_decode((string)file_get_contents($gate), true) : [];

        if (is_array($data) && !empty($data[$flag])) {
            return;
        }

        usleep(10_000);
    }

    throw new RuntimeException("Account race wait timed out (order={$order}, worker={$worker}).");
}

/** @param array<string, mixed> $data */
function concurrency_account_race_mark(string $statePath, int $worker, string $mark): void
{
    $dir = concurrency_state_dir($statePath);
    $gate = $dir . '/account-race-gate.json';
    $handle = fopen($gate, 'c+');

    if ($handle === false || !flock($handle, LOCK_EX)) {
        return;
    }

    $raw = stream_get_contents($handle);
    $data = is_string($raw) && $raw !== '' ? (json_decode($raw, true) ?: []) : [];

    if ($mark === 'delete_done' && $worker === 0) {
        $data['delete_done'] = true;
    }

    if ($mark === 'folder_done' && $worker === 1) {
        $data['folder_done'] = true;
    }

    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($data, JSON_UNESCAPED_SLASHES));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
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

    $race = $dir . '/account-race-gate.json';

    if (is_file($race)) {
        unlink($race);
    }
}