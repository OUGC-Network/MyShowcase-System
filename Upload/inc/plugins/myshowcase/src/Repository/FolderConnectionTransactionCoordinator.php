<?php

declare(strict_types=1);

namespace MyShowcase\Repository;

use DB_MySQLi;
use DB_PgSQL;
use DB_SQLite;
use MysqlPdoDbDriver;
use PostgresPdoDbDriver;
use RuntimeException;
use WeakMap;

/**
 * Folder-specific transaction ownership for one physical database connection (T5-D50 A).
 * Internal to the folder domain; not a public plugin API.
 */
final class FolderConnectionTransactionCoordinator
{
    /** @var WeakMap<object, int>|null spl_object_id of the FoldersRepository that owns the folder transaction */
    private static ?WeakMap $folderOwners = null;

    private static function owners(): WeakMap
    {
        if (self::$folderOwners === null) {
            self::$folderOwners = new WeakMap();
        }

        return self::$folderOwners;
    }

    /**
     * @param DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database
     */
    public static function connectionRoot(object $database): object
    {
        if (property_exists($database, 'write_link') && $database->write_link instanceof \PDO) {
            return $database->write_link;
        }

        if (property_exists($database, 'link') && is_object($database->link)) {
            return $database->link;
        }

        if (property_exists($database, 'db')) {
            $inner = $database->db;

            if ($inner instanceof \PDO) {
                return $inner;
            }

            if (is_object($inner)) {
                return $inner;
            }
        }

        return $database;
    }

    public static function assertCanAcquire(object $database, FoldersRepository $repository): void
    {
        $root = self::connectionRoot($database);
        $ownerId = self::owners()[$root] ?? null;
        $selfId = spl_object_id($repository);

        if ($ownerId !== null && $ownerId !== $selfId) {
            throw new RuntimeException('Folder transaction refused: connection already has a folder-owned transaction.');
        }

        if ($ownerId === null && self::detectExternalTransaction($database)) {
            throw new RuntimeException('Folder transaction refused: connection has an externally owned transaction.');
        }
    }

    public static function registerOwner(object $database, FoldersRepository $repository): void
    {
        self::owners()[self::connectionRoot($database)] = spl_object_id($repository);
    }

    public static function assertOwner(object $database, FoldersRepository $repository): void
    {
        $root = self::connectionRoot($database);
        $ownerId = self::owners()[$root] ?? null;

        if ($ownerId !== spl_object_id($repository)) {
            throw new RuntimeException('Folder transaction refused: this repository does not own the active transaction.');
        }
    }

    public static function releaseOwner(object $database, FoldersRepository $repository): void
    {
        $map = self::owners();
        $root = self::connectionRoot($database);

        if (($map[$root] ?? null) === spl_object_id($repository)) {
            unset($map[$root]);
        }
    }

    public static function folderOwnsConnection(object $database, FoldersRepository $repository): bool
    {
        $root = self::connectionRoot($database);

        return (self::owners()[$root] ?? null) === spl_object_id($repository);
    }

    public static function connectionHasFolderOwner(object $database): bool
    {
        $root = self::connectionRoot($database);

        return isset(self::owners()[$root]);
    }

    /**
     * @param DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database
     */
    private static function detectExternalTransaction(object $database): bool
    {
        return self::pdoInTransaction($database);
    }

  /** @param DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database */
    private static function pdoInTransaction(object $database): bool
    {
        if (property_exists($database, 'write_link') && $database->write_link instanceof \PDO) {
            return $database->write_link->inTransaction();
        }

        if (property_exists($database, 'db')) {
            $inner = $database->db;

            if ($inner instanceof \PDO) {
                return $inner->inTransaction();
            }

            if (is_object($inner) && method_exists($inner, 'inTransaction')) {
                return $inner->inTransaction();
            }
        }

        return false;
    }
}