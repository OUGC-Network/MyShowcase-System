<?php

declare(strict_types=1);

namespace MyShowcase\Repository;

use DB_MySQLi;
use DB_PgSQL;
use DB_SQLite;
use dbpdoEngine;
use MysqlPdoDbDriver;
use PostgresPdoDbDriver;
use mysqli;
use PDO;
use PgSql\Connection as PgSqlConnection;
use ReflectionProperty;
use RuntimeException;
use WeakMap;

/**
 * Folder-specific transaction ownership for one physical database connection (T5-D50 A).
 * Internal to the folder domain; not a public plugin API.
 */
final class FolderConnectionTransactionCoordinator
{
    public const STATE_IDLE = 'idle';
    public const STATE_ACTIVE = 'active';
    public const STATE_UNKNOWN = 'indeterminate';

    private const MYSQLI_SAVEPOINT_IDENTIFIER_MAX = 32;

    /** @var WeakMap<object, FoldersRepository>|null */
    private static ?WeakMap $folderOwners = null;

    /** @var WeakMap<object, true>|null Connections that must not start another folder transaction */
    private static ?WeakMap $blockedConnections = null;

    private static function owners(): WeakMap
    {
        if (self::$folderOwners === null) {
            self::$folderOwners = new WeakMap();
        }

        return self::$folderOwners;
    }

    private static function blocked(): WeakMap
    {
        if (self::$blockedConnections === null) {
            self::$blockedConnections = new WeakMap();
        }

        return self::$blockedConnections;
    }

    /**
     * @param DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database
     */
    public static function connectionRoot(object $database): object
    {
        $pdo = self::resolveWritePdo($database);

        if ($pdo instanceof PDO) {
            return $pdo;
        }

        $mysqli = self::resolveMysqli($database);

        if ($mysqli instanceof mysqli) {
            return $mysqli;
        }

        $pgsql = self::resolvePgsqlResource($database);

        if ($pgsql !== null) {
            return $pgsql;
        }

        if (property_exists($database, 'write_link') && is_object($database->write_link)) {
            return $database->write_link;
        }

        if (property_exists($database, 'link') && is_object($database->link)) {
            return $database->link;
        }

        if (property_exists($database, 'db') && is_object($database->db)) {
            return $database->db;
        }

        return $database;
    }

    public static function assertCanAcquire(object $database, FoldersRepository $repository): void
    {
        $root = self::connectionRoot($database);
        self::assertConnectionUsable($root);
        $existing = self::owners()[$root] ?? null;

        if ($existing instanceof FoldersRepository && $existing !== $repository) {
            throw new RuntimeException('Folder transaction refused: connection already has a folder-owned transaction.');
        }

        if ($existing === null) {
            $state = self::connectionTransactionState($database);

            if ($state === self::STATE_ACTIVE) {
                throw new RuntimeException('Folder transaction refused: connection has an externally owned transaction.');
            }

            if ($state === self::STATE_UNKNOWN) {
                throw new RuntimeException('Folder transaction refused: connection transaction state is indeterminate.');
            }
        }
    }

    public static function registerOwner(object $database, FoldersRepository $repository): void
    {
        self::owners()[self::connectionRoot($database)] = $repository;
    }

    public static function assertOwner(object $database, FoldersRepository $repository): void
    {
        $root = self::connectionRoot($database);
        $owner = self::owners()[$root] ?? null;

        if (!$owner instanceof FoldersRepository || $owner !== $repository) {
            throw new RuntimeException('Folder transaction refused: this repository does not own the active transaction.');
        }
    }

    public static function releaseOwner(object $database, FoldersRepository $repository): void
    {
        $map = self::owners();
        $root = self::connectionRoot($database);
        $owner = $map[$root] ?? null;

        if ($owner instanceof FoldersRepository && $owner === $repository) {
            unset($map[$root]);
        }
    }

    public static function folderOwnsConnection(object $database, FoldersRepository $repository): bool
    {
        $root = self::connectionRoot($database);
        $owner = self::owners()[$root] ?? null;

        return $owner instanceof FoldersRepository && $owner === $repository;
    }

    public static function connectionHasFolderOwner(object $database): bool
    {
        $root = self::connectionRoot($database);

        return (self::owners()[$root] ?? null) instanceof FoldersRepository;
    }

    public static function markConnectionUnusable(object $database): void
    {
        self::blocked()[self::connectionRoot($database)] = true;
    }

    public static function connectionTransactionState(object $database): string
    {
        $pdo = self::resolveWritePdo($database);

        if ($pdo instanceof PDO) {
            try {
                return $pdo->inTransaction() ? self::STATE_ACTIVE : self::STATE_IDLE;
            } catch (\Throwable) {
                return self::STATE_UNKNOWN;
            }
        }

        $mysqli = self::resolveMysqli($database);

        if ($mysqli instanceof mysqli) {
            return self::mysqliTransactionState($mysqli);
        }

        $pgsql = self::resolvePgsqlResource($database);

        if ($pgsql !== null) {
            return self::pgsqlResourceTransactionState($pgsql);
        }

        return self::STATE_UNKNOWN;
    }

    /**
     * @param DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database
     */
    private static function resolveWritePdo(object $database): ?PDO
    {
        if (property_exists($database, 'write_link') && $database->write_link instanceof PDO) {
            return $database->write_link;
        }

        if (property_exists($database, 'db')) {
            $inner = $database->db;

            if ($inner instanceof PDO) {
                return $inner;
            }

            if ($inner instanceof dbpdoEngine) {
                return self::pdoFromDbpdoEngine($inner);
            }
        }

        return null;
    }

    /**
     * @param DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database
     */
    private static function resolveMysqli(object $database): ?mysqli
    {
        if (!property_exists($database, 'write_link')) {
            return null;
        }

        return $database->write_link instanceof mysqli ? $database->write_link : null;
    }

    /**
     * @param DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database
     */
    private static function resolvePgsqlResource(object $database): mixed
    {
        if (!property_exists($database, 'write_link')) {
            return null;
        }

        $link = $database->write_link;

        if ($link instanceof PgSqlConnection) {
            return $link;
        }

        if (!is_resource($link) || !function_exists('pg_transaction_status')) {
            return null;
        }

        $type = function_exists('get_resource_type') ? get_resource_type($link) : '';

        return $type === 'pgsql link' || $type === 'pgsql link (closed)' ? $link : null;
    }

    private static function pdoFromDbpdoEngine(dbpdoEngine $engine): ?PDO
    {
        try {
            $property = new ReflectionProperty(dbpdoEngine::class, 'db');
            $property->setAccessible(true);
            $pdo = $property->getValue($engine);

            return $pdo instanceof PDO ? $pdo : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function mysqliProbeSavepointName(): ?string
    {
        try {
            $suffix = bin2hex(random_bytes(8));
        } catch (\Throwable) {
            return null;
        }

        $name = 'msc_ftx_' . $suffix;

        return strlen($name) <= self::MYSQLI_SAVEPOINT_IDENTIFIER_MAX ? $name : null;
    }

    private static function mysqliTransactionState(mysqli $link): string
    {
        $savepoint = self::mysqliProbeSavepointName();

        if ($savepoint === null) {
            return self::STATE_UNKNOWN;
        }

        try {
            if (!$link->query('SAVEPOINT ' . $savepoint)) {
                return self::STATE_UNKNOWN;
            }
        } catch (\Throwable) {
            return self::STATE_UNKNOWN;
        }

        try {
            $released = $link->query('RELEASE SAVEPOINT ' . $savepoint);

            if ($released) {
                return self::STATE_ACTIVE;
            }

            if ($link->errno === 1305) {
                return self::STATE_IDLE;
            }

            return self::STATE_UNKNOWN;
        } catch (\Throwable $exception) {
            if ($exception instanceof \mysqli_sql_exception && (int)$exception->getCode() === 1305) {
                return self::STATE_IDLE;
            }

            return self::STATE_UNKNOWN;
        }
    }

    /** @param PgSqlConnection|resource $connection */
    private static function syncPgsqlConnection(mixed $connection): bool
    {
        $iterations = 0;
        $maxIterations = 100;

        while (@pg_connection_busy($connection)) {
            if (++$iterations > $maxIterations) {
                return false;
            }

            usleep(1_000);
        }

        return true;
    }

    private static function pgsqlResourceTransactionState(mixed $connection): string
    {
        try {
            if (!self::syncPgsqlConnection($connection)) {
                return self::STATE_UNKNOWN;
            }

            $status = @pg_transaction_status($connection);

            if ($status === false) {
                return self::STATE_UNKNOWN;
            }

            return match ($status) {
                PGSQL_TRANSACTION_IDLE => self::STATE_IDLE,
                PGSQL_TRANSACTION_INTRANS, PGSQL_TRANSACTION_INERROR => self::STATE_ACTIVE,
                PGSQL_TRANSACTION_ACTIVE => self::STATE_ACTIVE,
                PGSQL_TRANSACTION_UNKNOWN => self::STATE_UNKNOWN,
                default => self::STATE_UNKNOWN,
            };
        } catch (\Throwable) {
            return self::STATE_UNKNOWN;
        }
    }

    private static function assertConnectionUsable(object $root): void
    {
        if (isset(self::blocked()[$root])) {
            throw new RuntimeException('Folder transaction refused: connection is not available for folder mutations.');
        }
    }
}