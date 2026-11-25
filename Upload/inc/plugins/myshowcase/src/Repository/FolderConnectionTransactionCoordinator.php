<?php

declare(strict_types=1);

namespace MyShowcase\Repository;

use DB_MySQLi;
use DB_PgSQL;
use DB_SQLite;
use dbpdoEngine;
use MysqlPdoDbDriver;
use PostgresPdoDbDriver;
use PDO;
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

        return self::STATE_UNKNOWN;
    }

    /**
     * @internal Folder regression harness only.
     */
    public static function harnessSimulateIndeterminateState(object $database): void
    {
        self::markConnectionUnusable($database);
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

    private static function assertConnectionUsable(object $root): void
    {
        if (isset(self::blocked()[$root])) {
            throw new RuntimeException('Folder transaction refused: connection is not available for folder mutations.');
        }
    }
}