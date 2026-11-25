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

    $db->write_query('PRAGMA busy_timeout=60000');
    $db->write_query('PRAGMA journal_mode=WAL');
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
}