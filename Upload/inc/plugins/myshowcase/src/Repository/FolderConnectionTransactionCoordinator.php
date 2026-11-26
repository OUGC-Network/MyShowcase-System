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

    private const MYSQLI_SAVEPOINT_PROBE = 'msc_folder_txn_probe';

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

    private static function mysqliTransactionState(mysqli $link): string
    {
        try {
            if (!$link->query('SAVEPOINT ' . self::MYSQLI_SAVEPOINT_PROBE)) {
                return self::STATE_IDLE;
            }

            try {
                return $link->query('RELEASE SAVEPOINT ' . self::MYSQLI_SAVEPOINT_PROBE)
                    ? self::STATE_ACTIVE
                    : self::STATE_UNKNOWN;
            } catch (\Throwable) {
                return self::STATE_IDLE;
            }
        } catch (\Throwable) {
            return self::STATE_UNKNOWN;
        }
    }

    /** @param resource $connection */
    private static function pgsqlResourceTransactionState(mixed $connection): string
    {
        $status = @pg_transaction_status($connection);

        if ($status === false) {
            return self::STATE_UNKNOWN;
        }

        return in_array($status, [PGSQL_TRANSACTION_ACTIVE, PGSQL_TRANSACTION_INTRANS, PGSQL_TRANSACTION_INERROR], true)
            ? self::STATE_ACTIVE
            : self::STATE_IDLE;
    }

    private static function assertConnectionUsable(object $root): void
    {
        if (isset(self::blocked()[$root])) {
            throw new RuntimeException('Folder transaction refused: connection is not available for folder mutations.');
        }
    }
}