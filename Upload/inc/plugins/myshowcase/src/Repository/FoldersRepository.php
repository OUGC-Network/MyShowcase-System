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

    private int $transaction_depth = 0;

    public function __construct(
        private readonly DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database,
        private ?ShowcaseEntity $showcase = null,
    ) {
    }

    public function setShowcase(ShowcaseEntity $showcase): void
    {
        $this->showcase = $showcase;
    }

    /** @return bool true when this call opened the outer transaction */
    public function begin(): bool
    {
        if ($this->transaction_depth > 0) {
            ++$this->transaction_depth;

            return false;
        }

        $engine = SchemaManager::engine();

        if ($engine === SchemaManager::ENGINE_SQLITE) {
            $this->database->write_query('BEGIN IMMEDIATE');
        } else {
            $this->database->write_query(self::BEGIN[$engine] ?? self::BEGIN[SchemaManager::ENGINE_MYSQL]);
        }

        $this->transaction_depth = 1;

        return true;
    }

    public function commit(): void
    {
        if ($this->transaction_depth === 0) {
            return;
        }

        --$this->transaction_depth;

        if ($this->transaction_depth === 0) {
            $this->database->write_query('COMMIT');
        }
    }

    public function rollback(): void
    {
        if ($this->transaction_depth === 0) {
            return;
        }

        $this->transaction_depth = 0;
        $this->database->write_query('ROLLBACK');
    }

    /** Locks the showcase configuration row for folder mutations on this showcase. */
    public function lockShowcaseConfig(int $showcase_id): void
    {
        $prefix = $this->database->table_prefix;
        $table = $prefix . 'myshowcase_config';

        // PostgreSQL PDO cannot SELECT ... FOR UPDATE through the driver's cursor; a no-op UPDATE locks the row on every engine.
        $this->database->write_query(
            "UPDATE {$table} SET showcase_id='{$showcase_id}' WHERE showcase_id='{$showcase_id}'"
        );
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
        $entries = new FolderEntriesRepository($this->database);
        $entries->deleteForShowcase($showcase_id);
        $this->database->delete_query(self::TABLE, "showcase_id='{$showcase_id}'");
    }

    /**
     * @param int[] $user_ids
     */
    public function deleteForUsers(array $user_ids): void
    {
        $user_ids = array_values(array_filter(array_map('intval', $user_ids), static fn(int $id): bool => $id > 0));

        if ($user_ids === []) {
            return;
        }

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