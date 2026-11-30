<?php

declare(strict_types=1);

/**
 * Supplementary coordinator contract checks (not a three-engine board run).
 */

define('MyShowcase\ROOT', dirname(__DIR__, 2) . '/Upload/inc/plugins/myshowcase');

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'MyShowcase\\')) {
        $file = \MyShowcase\ROOT . '/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    }
});

use MyShowcase\Repository\FolderConnectionTransactionCoordinator;
use MyShowcase\Repository\FoldersRepository;

$passes = 0;
$failures = [];

$check = static function (bool $condition, string $name) use (&$passes, &$failures): void {
    if ($condition) {
        ++$passes;
    } else {
        $failures[] = $name;
        echo "FAIL {$name}\n";
    }
};

$unknownDriver = new stdClass();
$check(
    FolderConnectionTransactionCoordinator::connectionTransactionState($unknownDriver)
        === FolderConnectionTransactionCoordinator::STATE_UNKNOWN,
    'coordinator indeterminate state for unsupported driver surface'
);

$tmp = tempnam(sys_get_temp_dir(), 'msc-coord-');
if ($tmp !== false) {
    $pdoA = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdoB = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $wrapA = (object)['write_link' => $pdoA];
    $wrapB = (object)['write_link' => $pdoB];
    $rootA = FolderConnectionTransactionCoordinator::connectionRoot($wrapA);
    $rootB = FolderConnectionTransactionCoordinator::connectionRoot($wrapB);
    $check($rootA !== $rootB, 'coordinator distinct PDO roots stay independent');
    FolderConnectionTransactionCoordinator::markConnectionUnusable($wrapA);
    $blocked = false;

    try {
        FolderConnectionTransactionCoordinator::assertCanAcquire($wrapA, (new ReflectionClass(FoldersRepository::class))->newInstanceWithoutConstructor());
    } catch (RuntimeException) {
        $blocked = true;
    }

    $check($blocked, 'coordinator blocks acquisition after recovery marked connection unusable');
    @unlink($tmp);
}

$repository = (new ReflectionClass(FoldersRepository::class))->newInstanceWithoutConstructor();
$indeterminateRefused = false;

try {
    FolderConnectionTransactionCoordinator::assertCanAcquire($unknownDriver, $repository);
} catch (RuntimeException) {
    $indeterminateRefused = true;
}

$check($indeterminateRefused, 'coordinator refuses acquisition before start when state is indeterminate');
$check(!$repository->ownsTransaction(), 'coordinator did not register ownership after indeterminate refusal');

$mysqliPort = getenv('MYSQL_PORT') ?: '3307';
$mysqliHost = getenv('MYSQL_HOST') ?: '127.0.0.1';
$mysqliUser = getenv('MYSQL_USER') ?: 'root';

if ($mysqliHost === '127.0.0.1' && $mysqliPort === '3307' && extension_loaded('mysqli')) {
    $mysqli = null;

    try {
        $mysqli = new mysqli($mysqliHost, $mysqliUser, getenv('MYSQL_PASSWORD') ?: '', 'mysql', (int)$mysqliPort);
    } catch (mysqli_sql_exception) {
        $mysqli = null;
    }

    if ($mysqli instanceof mysqli && !$mysqli->connect_errno) {
        $wrap = (object)['write_link' => $mysqli];
        $check(
            FolderConnectionTransactionCoordinator::connectionTransactionState($wrap) === FolderConnectionTransactionCoordinator::STATE_IDLE,
            'mysqli transaction probe reports idle when no transaction'
        );
        $mysqli->begin_transaction();
        $check(
            FolderConnectionTransactionCoordinator::connectionTransactionState($wrap) === FolderConnectionTransactionCoordinator::STATE_ACTIVE,
            'mysqli transaction probe reports active inside transaction'
        );
        $mysqli->rollback();

        $mysqli->begin_transaction();
        $mysqli->query('SAVEPOINT msc_folder_txn_probe');
        $before = FolderConnectionTransactionCoordinator::connectionTransactionState($wrap);
        $stillThere = $mysqli->query('RELEASE SAVEPOINT msc_folder_txn_probe');
        $refused = false;

        try {
            FolderConnectionTransactionCoordinator::assertCanAcquire($wrap, $repository);
        } catch (RuntimeException) {
            $refused = true;
        }

        $check($before === FolderConnectionTransactionCoordinator::STATE_ACTIVE, 'mysqli external transaction active before refusal');
        $check($refused, 'mysqli folder acquisition refused with external transaction');
        $check((bool)$stillThere, 'mysqli external savepoint released after inspection');
        $mysqli->rollback();

        $mysqli->begin_transaction();
        $mysqli->query('SAVEPOINT msc_folder_txn_state_probe');
        $collisionBefore = FolderConnectionTransactionCoordinator::connectionTransactionState($wrap);
        $legacyRelease = $mysqli->query('RELEASE SAVEPOINT msc_folder_txn_state_probe');
        $mysqli->query('SAVEPOINT msc_folder_txn_state_probe');
        $secondState = FolderConnectionTransactionCoordinator::connectionTransactionState($wrap);
        $legacyStill = $mysqli->query('RELEASE SAVEPOINT msc_folder_txn_state_probe');

        $check($collisionBefore === FolderConnectionTransactionCoordinator::STATE_ACTIVE, 'mysqli legacy fixed-name savepoint tolerates probe');
        $check((bool)$legacyRelease, 'mysqli legacy fixed-name savepoint released after probe');
        $check($secondState === FolderConnectionTransactionCoordinator::STATE_ACTIVE, 'mysqli probe does not collide with legacy fixed savepoint name');
        $check((bool)$legacyStill, 'mysqli legacy fixed-name savepoint still usable after second probe');
        $mysqli->rollback();

        try {
            $closed = new mysqli($mysqliHost, $mysqliUser, getenv('MYSQL_PASSWORD') ?: '', 'mysql', (int)$mysqliPort);
        } catch (mysqli_sql_exception) {
            $closed = null;
        }

        if ($closed instanceof mysqli) {
            $closedWrap = (object)['write_link' => $closed];
            $closed->close();
            try {
                $closedState = FolderConnectionTransactionCoordinator::connectionTransactionState($closedWrap);
                $check(
                    $closedState !== FolderConnectionTransactionCoordinator::STATE_IDLE,
                    'mysqli unexpected probe failure does not classify as idle'
                );
            } catch (\Throwable) {
                $check(true, 'mysqli unexpected probe failure does not classify as idle');
            }
        } else {
            $check(false, 'mysqli duplicate connection for closed-link probe');
        }

        $mysqli->close();
    } else {
        $failures[] = 'mysqli scratch endpoint connect failed';
        echo "FAIL mysqli scratch endpoint connect failed\n";
    }
} else {
    $failures[] = 'mysqli extension or scratch endpoint unavailable';
    echo "FAIL mysqli extension or scratch endpoint unavailable\n";
}

$pgsqlPort = getenv('PGPORT') ?: '5433';
$pgsqlHost = getenv('PGHOST') ?: '127.0.0.1';
$pgsqlUser = getenv('PGUSER') ?: 'omarpg';

if ($pgsqlHost === '127.0.0.1' && $pgsqlPort === '5433' && function_exists('pg_connect')) {
    $pg = @pg_connect("host={$pgsqlHost} port={$pgsqlPort} dbname=postgres user={$pgsqlUser}");

    if ($pg !== false) {
        $wrap = (object)['write_link' => $pg];
        $check(
            FolderConnectionTransactionCoordinator::connectionTransactionState($wrap) === FolderConnectionTransactionCoordinator::STATE_IDLE,
            'pgsql pg_transaction_status reports idle when no transaction'
        );
        @pg_query($pg, 'BEGIN');
        $check(
            FolderConnectionTransactionCoordinator::connectionTransactionState($wrap) === FolderConnectionTransactionCoordinator::STATE_ACTIVE,
            'pgsql pg_transaction_status reports active inside transaction'
        );
        @pg_query($pg, 'ROLLBACK');

        @pg_query($pg, 'BEGIN');
        $send = @pg_send_query($pg, 'SELECT pg_sleep(0.35)');
        $check($send, 'pgsql async command dispatched');
        $started = microtime(true);
        $busyState = FolderConnectionTransactionCoordinator::connectionTransactionState($wrap);
        $elapsedMs = (microtime(true) - $started) * 1000;
        $check(
            $busyState === FolderConnectionTransactionCoordinator::STATE_UNKNOWN,
            'pgsql busy async connection classified indeterminate'
        );
        $check($elapsedMs < 250, 'pgsql busy connection inspection bounded');
        $refusedWhileBusy = false;

        try {
            FolderConnectionTransactionCoordinator::assertCanAcquire($wrap, $repository);
        } catch (RuntimeException) {
            $refusedWhileBusy = true;
        }

        $check($refusedWhileBusy, 'pgsql folder acquisition refused while connection busy');
        $deadline = microtime(true) + 2.0;

        while (@pg_connection_busy($pg) && microtime(true) < $deadline) {
            usleep(5_000);
        }

        $asyncResult = @pg_get_result($pg);

        if ($asyncResult !== false) {
            @pg_result_status($asyncResult);
        }

        $check($asyncResult !== false, 'pgsql async query result available to caller after inspection');
        @pg_query($pg, 'ROLLBACK');
        $check(
            FolderConnectionTransactionCoordinator::connectionTransactionState($wrap) === FolderConnectionTransactionCoordinator::STATE_IDLE,
            'pgsql connection idle after async command consumed'
        );

        @pg_close($pg);

        try {
            $closedState = FolderConnectionTransactionCoordinator::connectionTransactionState($wrap);
            $check(
                $closedState !== FolderConnectionTransactionCoordinator::STATE_IDLE,
                'pgsql closed connection does not classify as idle'
            );
        } catch (\Throwable) {
            $check(true, 'pgsql closed connection does not classify as idle');
        }
    } else {
        $failures[] = 'pgsql scratch endpoint connect failed';
        echo "FAIL pgsql scratch endpoint connect failed\n";
    }
} else {
    $failures[] = 'pgsql extension or scratch endpoint unavailable';
    echo "FAIL pgsql extension or scratch endpoint unavailable\n";
}

echo json_encode(['passes' => $passes, 'failures' => $failures], JSON_UNESCAPED_SLASHES) . "\n";
exit($failures === [] ? 0 : 1);