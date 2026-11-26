<?php

declare(strict_types=1);

namespace MyShowcase\Repository;

use DB_MySQLi;
use DB_PgSQL;
use DB_SQLite;
use DateTime;
use MysqlPdoDbDriver;
use PostgresPdoDbDriver;
use MyShowcase\Entity\ShowcaseEntity;
use MyShowcase\Service\SchemaManager;
use MyShowcase\Util\StringUtil;
use RuntimeException;

use function MyShowcase\Plugin\Functions\omitEmptyAutoIncrement;
use function MyShowcase\Plugin\Functions\sanitizeTableFieldValue;

use const MyShowcase\Plugin\Core\TABLES_DATA;

/**
 * Rows of myshowcase_folders. Showcase-scoped; ordering is per (showcase_id, user_id).
 */
class FoldersRepository
{
    private const TABLE = 'myshowcase_folders';

    private const BEGIN = [
        SchemaManager::ENGINE_MYSQL => 'START TRANSACTION',
        SchemaManager::ENGINE_PGSQL => 'BEGIN',
        SchemaManager::ENGINE_SQLITE => 'BEGIN',
    ];

  /** True when this instance opened the outer folder transaction on the connection. */
    private bool $owns_transaction = false;

    public function __construct(
        private readonly DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database,
        private ?ShowcaseEntity $showcase = null,
    ) {
    }

    public function setShowcase(ShowcaseEntity $showcase): void
    {
        $this->showcase = $showcase;
    }

    public function ownsTransaction(): bool
    {
        return $this->owns_transaction;
    }

    /** Opens the outer folder transaction on this connection. Nested calls on this instance are refused. */
    public function begin(): void
    {
        if ($this->owns_transaction) {
            throw new RuntimeException('Nested folder transactions are not supported on FoldersRepository.');
        }

        FolderConnectionTransactionCoordinator::assertCanAcquire($this->database, $this);

        $engine = SchemaManager::engine();

        $started = false;

        try {
            if ($engine === SchemaManager::ENGINE_SQLITE) {
                $started = $this->database->write_query('BEGIN IMMEDIATE') !== false;
            } else {
                $statement = $this->database->write_query(self::BEGIN[$engine] ?? self::BEGIN[SchemaManager::ENGINE_MYSQL]);
                $started = $statement !== false;
            }
        } catch (\Throwable $exception) {
            throw new RuntimeException('Folder transaction acquisition failed: ' . $exception->getMessage(), 0, $exception);
        }

        if (!$started) {
            throw new RuntimeException('Folder transaction acquisition failed: driver rejected transaction start.');
        }

        if ($engine !== SchemaManager::ENGINE_SQLITE) {
            $afterStart = FolderConnectionTransactionCoordinator::connectionTransactionState($this->database);

            if ($afterStart !== FolderConnectionTransactionCoordinator::STATE_ACTIVE) {
                $this->abortUnconfirmedStart($engine);

                throw new RuntimeException('Folder transaction acquisition failed: connection did not enter an active folder transaction.');
            }
        }

        $this->owns_transaction = true;
        FolderConnectionTransactionCoordinator::registerOwner($this->database, $this);
    }

    public function commit(): void
    {
        if (!$this->owns_transaction) {
            if (
                FolderConnectionTransactionCoordinator::connectionHasFolderOwner($this->database)
                && !FolderConnectionTransactionCoordinator::folderOwnsConnection($this->database, $this)
            ) {
                throw new RuntimeException('Folder transaction refused: this repository does not own the active transaction.');
            }

            return;
        }

        FolderConnectionTransactionCoordinator::assertOwner($this->database, $this);

        $this->releaseTransaction('COMMIT');
    }

    public function rollback(): void
    {
        if (!$this->owns_transaction) {
            if (
                FolderConnectionTransactionCoordinator::connectionHasFolderOwner($this->database)
                && !FolderConnectionTransactionCoordinator::folderOwnsConnection($this->database, $this)
            ) {
                throw new RuntimeException('Folder transaction refused: this repository does not own the active transaction.');
            }

            return;
        }

        FolderConnectionTransactionCoordinator::assertOwner($this->database, $this);

        $this->releaseTransaction('ROLLBACK');
    }

    private function releaseTransaction(string $sql): void
    {
        $statement = $this->database->write_query($sql);
        $state = FolderConnectionTransactionCoordinator::connectionTransactionState($this->database);

        if ($statement === false) {
            if (
                $state === FolderConnectionTransactionCoordinator::STATE_ACTIVE
                && FolderConnectionTransactionCoordinator::folderOwnsConnection($this->database, $this)
            ) {
                throw new RuntimeException("Folder transaction {$sql} failed; folder-owned transaction remains active.");
            }

            if (
                $state === FolderConnectionTransactionCoordinator::STATE_IDLE
                && FolderConnectionTransactionCoordinator::folderOwnsConnection($this->database, $this)
            ) {
                if ($this->attemptOwnerRecoveryRollback()) {
                    $state = FolderConnectionTransactionCoordinator::connectionTransactionState($this->database);

                    if ($state === FolderConnectionTransactionCoordinator::STATE_IDLE) {
                        $this->owns_transaction = false;
                        FolderConnectionTransactionCoordinator::releaseOwner($this->database, $this);

                        throw new RuntimeException("Folder transaction {$sql} failed.");
                    }
                }

                FolderConnectionTransactionCoordinator::markConnectionUnusable($this->database);
                $this->owns_transaction = false;

                throw new RuntimeException("Folder transaction {$sql} failed.");
            }

            FolderConnectionTransactionCoordinator::markConnectionUnusable($this->database);
            $this->owns_transaction = false;

            throw new RuntimeException("Folder transaction {$sql} failed.");
        }

        if ($state === FolderConnectionTransactionCoordinator::STATE_ACTIVE) {
            if (FolderConnectionTransactionCoordinator::folderOwnsConnection($this->database, $this)) {
                throw new RuntimeException("Folder transaction {$sql} left an active folder-owned transaction.");
            }

            FolderConnectionTransactionCoordinator::markConnectionUnusable($this->database);
            $this->owns_transaction = false;

            throw new RuntimeException("Folder transaction {$sql} left an active database transaction.");
        }

        if ($state === FolderConnectionTransactionCoordinator::STATE_UNKNOWN) {
            if (FolderConnectionTransactionCoordinator::folderOwnsConnection($this->database, $this)) {
                if ($this->attemptOwnerRecoveryRollback()) {
                    $state = FolderConnectionTransactionCoordinator::connectionTransactionState($this->database);

                    if ($state === FolderConnectionTransactionCoordinator::STATE_IDLE) {
                        $this->owns_transaction = false;
                        FolderConnectionTransactionCoordinator::releaseOwner($this->database, $this);

                        throw new RuntimeException("Folder transaction {$sql} left an indeterminate connection state.");
                    }
                }
            }

            FolderConnectionTransactionCoordinator::markConnectionUnusable($this->database);
            $this->owns_transaction = false;

            throw new RuntimeException("Folder transaction {$sql} left an indeterminate connection state.");
        }

        $this->owns_transaction = false;
        FolderConnectionTransactionCoordinator::releaseOwner($this->database, $this);
    }

    private function abortUnconfirmedStart(string $engine): void
    {
        try {
            if ($this->database->write_query('ROLLBACK') === false) {
                FolderConnectionTransactionCoordinator::markConnectionUnusable($this->database);

                return;
            }

            $state = FolderConnectionTransactionCoordinator::connectionTransactionState($this->database);

            if ($state !== FolderConnectionTransactionCoordinator::STATE_IDLE) {
                FolderConnectionTransactionCoordinator::markConnectionUnusable($this->database);
            }
        } catch (\Throwable) {
            FolderConnectionTransactionCoordinator::markConnectionUnusable($this->database);
        }
    }

    private function attemptOwnerRecoveryRollback(): bool
    {
        try {
            if ($this->database->write_query('ROLLBACK') === false) {
                FolderConnectionTransactionCoordinator::markConnectionUnusable($this->database);

                return false;
            }

            $state = FolderConnectionTransactionCoordinator::connectionTransactionState($this->database);

            if ($state === FolderConnectionTransactionCoordinator::STATE_IDLE) {
                return true;
            }

            FolderConnectionTransactionCoordinator::markConnectionUnusable($this->database);

            return false;
        } catch (\Throwable) {
            FolderConnectionTransactionCoordinator::markConnectionUnusable($this->database);

            return false;
        }
    }

    /**
     * Serializes folder mutations on one showcase by locking its configuration row.
     *
     * SQLite: the row-changing statement runs inside BEGIN IMMEDIATE, which takes the database write lock.
     * MySQL (InnoDB): UPDATE on the indexed primary key acquires an exclusive row lock until COMMIT.
     * PostgreSQL: the same UPDATE locks the row; SELECT … FOR UPDATE is not used because the PDO driver
     * cannot hold a FOR UPDATE cursor through MyBB's query API on every code path.
     */
    public function lockShowcaseConfig(int $showcase_id): void
    {
        $prefix = $this->database->table_prefix;
        $table = $prefix . 'myshowcase_config';

        $this->database->write_query(
            "UPDATE {$table} SET showcase_id='{$showcase_id}' WHERE showcase_id='{$showcase_id}'"
        );
    }

    /** Row lock on the owner account to serialize against user deletion (all supported engines). */
    public function lockUserRow(int $user_id): void
    {
        if ($user_id <= 0) {
            return;
        }

        $prefix = $this->database->table_prefix;
        $table = $prefix . 'users';

        $this->database->write_query("UPDATE {$table} SET uid='{$user_id}' WHERE uid='{$user_id}'");
    }

    /** Locks every showcase configuration row in stable order for account-wide folder cleanup. */
    public function lockAllShowcaseConfigurations(): void
    {
        $showcase_ids = [];

        $query = $this->database->simple_select('myshowcase_config', 'showcase_id');

        while ($row = $this->database->fetch_array($query)) {
            $showcase_ids[] = (int)$row['showcase_id'];
        }

        sort($showcase_ids);

        foreach ($showcase_ids as $showcase_id) {
            $this->lockShowcaseConfig($showcase_id);
        }
    }

    public function deleteForEntryWithShowcaseLock(int $showcase_id, int $entry_id): void
    {
        $this->begin();

        try {
            $this->lockShowcaseConfig($showcase_id);
            (new FolderEntriesRepository($this->database))->deleteForEntry($showcase_id, $entry_id);
            $this->commit();
        } catch (\Throwable $exception) {
            $this->rollback();

            throw $exception;
        }
    }

    public function deleteForShowcaseWithLock(int $showcase_id): void
    {
        $this->begin();

        try {
            $this->lockShowcaseConfig($showcase_id);
            $this->deleteForShowcaseUnlocked($showcase_id);
            $this->database->delete_query('myshowcase_config', "showcase_id='{$showcase_id}'");
            $this->commit();
        } catch (\Throwable $exception) {
            $this->rollback();

            throw $exception;
        }
    }

    /**
     * @param int[] $user_ids
     */
    public function deleteForUsersWithLock(array $user_ids): void
    {
        $user_ids = array_values(array_filter(array_map('intval', $user_ids), static fn(int $id): bool => $id > 0));

        if ($user_ids === []) {
            return;
        }

        $this->begin();

        try {
            foreach ($user_ids as $user_id) {
                $this->lockUserRow($user_id);
            }

            $this->lockAllShowcaseConfigurations();
            $this->deleteForUsersUnlocked($user_ids);
            $this->commit();
        } catch (\Throwable $exception) {
            $this->rollback();

            throw $exception;
        }
    }

    /**
     * @return array{folders_max_per_user: int, folders_multiple_membership: int}|array{}
     */
    public function readFolderSettings(int $showcase_id): array
    {
        $row = $this->database->fetch_array(
            $this->database->simple_select(
                'myshowcase_config',
                'folders_max_per_user, folders_multiple_membership',
                "showcase_id='{$showcase_id}'",
                ['limit' => 1]
            )
        );

        return $row ?: [];
    }

    public function userExists(int $user_id): bool
    {
        if ($user_id <= 0) {
            return false;
        }

        $row = $this->database->fetch_array(
            $this->database->simple_select('users', 'uid', "uid='{$user_id}'", ['limit' => 1])
        );

        return !empty($row);
    }

    public function showcaseExists(int $showcase_id): bool
    {
        if ($showcase_id <= 0) {
            return false;
        }

        $row = $this->database->fetch_array(
            $this->database->simple_select('myshowcase_config', 'showcase_id', "showcase_id='{$showcase_id}'", ['limit' => 1])
        );

        return !empty($row);
    }

    public function countForOwner(int $showcase_id, int $user_id): int
    {
        $row = $this->database->fetch_array(
            $this->database->simple_select(
                self::TABLE,
                'COUNT(folder_id) AS total',
                "showcase_id='{$showcase_id}' AND user_id='{$user_id}'"
            )
        );

        return (int)($row['total'] ?? 0);
    }

    public function nextDisplayOrder(int $showcase_id, int $user_id): int
    {
        $row = $this->database->fetch_array(
            $this->database->simple_select(
                self::TABLE,
                'MAX(display_order) AS max_order',
                "showcase_id='{$showcase_id}' AND user_id='{$user_id}'"
            )
        );

        return (int)($row['max_order'] ?? 0) + 1;
    }

    public function generateUniquePublicId(): string
    {
        $util = new StringUtil();

        do {
            $public_id = $util->generatePublicId();
            $existing = $this->database->fetch_array(
                $this->database->simple_select(self::TABLE, 'folder_id', "public_id='" . $this->database->escape_string($public_id) . "'", ['limit' => 1])
            );
        } while (!empty($existing));

        return $public_id;
    }

    public function queryFolder(array $where_clauses, array|string $fields = '*', array $options = []): array
    {
        if (is_array($fields)) {
            $fields = implode(', ', $fields);
        }

        $query = $this->database->simple_select(self::TABLE, $fields, implode(' AND ', $where_clauses), $options);

        return $this->database->fetch_array($query) ?: [];
    }

    /**
     * @return iterable<array>
     */
    public function queryFolders(array $where_clauses, array|string $fields = '*', array $options = []): iterable
    {
        if (is_array($fields)) {
            $fields = implode(', ', $fields);
        }

        $query = $this->database->simple_select(self::TABLE, $fields, implode(' AND ', $where_clauses), $options);

        while ($row = $this->database->fetch_array($query)) {
            yield $row;
        }
    }

    public function insertFolder(array $data): int
    {
        $insert = [];

        foreach (TABLES_DATA[self::TABLE] as $field_name => $definition) {
            if (in_array($field_name, ['unique_keys', 'keys'], true)) {
                continue;
            }

            if (array_key_exists($field_name, $data)) {
                $insert[$field_name] = sanitizeTableFieldValue($data[$field_name], $definition['type']);
            }
        }

        return (int)$this->database->insert_query(
            self::TABLE,
            omitEmptyAutoIncrement($insert, TABLES_DATA[self::TABLE])
        );
    }

    public function updateFolder(int $folder_id, array $data): void
    {
        $update = [];

        foreach ($data as $field_name => $value) {
            if (!isset(TABLES_DATA[self::TABLE][$field_name])) {
                continue;
            }

            $update[$field_name] = sanitizeTableFieldValue($value, TABLES_DATA[self::TABLE][$field_name]['type']);
        }

        if ($update === []) {
            return;
        }

        $this->database->update_query(self::TABLE, $update, "folder_id='{$folder_id}'");
    }

    public function deleteFolder(int $folder_id): void
    {
        $this->database->delete_query(self::TABLE, "folder_id='{$folder_id}'");
    }

    public function deleteForShowcase(int $showcase_id): void
    {
        $this->deleteForShowcaseWithLock($showcase_id);
    }

    /**
     * @param int[] $user_ids
     */
    public function deleteForUsers(array $user_ids): void
    {
        $this->deleteForUsersWithLock($user_ids);
    }

    private function deleteForShowcaseUnlocked(int $showcase_id): void
    {
        $entries = new FolderEntriesRepository($this->database);
        $entries->deleteForShowcase($showcase_id);
        $this->database->delete_query(self::TABLE, "showcase_id='{$showcase_id}'");
    }

    /**
     * @param int[] $user_ids
     */
    private function deleteForUsersUnlocked(array $user_ids): void
    {
        $list = implode("','", $user_ids);
        $entries = new FolderEntriesRepository($this->database);

        foreach ($this->queryFolders(["user_id IN ('{$list}')"], 'folder_id, showcase_id') as $folder) {
            $entries->deleteForFolder((int)$folder['folder_id']);
        }

        $this->database->delete_query(self::TABLE, "user_id IN ('{$list}')");
    }

    public function now(): string
    {
        return (new DateTime('@' . TIME_NOW))->format('Y-m-d H:i:s');
    }
}