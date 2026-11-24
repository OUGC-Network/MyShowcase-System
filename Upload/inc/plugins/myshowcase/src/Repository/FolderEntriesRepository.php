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

use function MyShowcase\Plugin\Functions\omitEmptyAutoIncrement;
use function MyShowcase\Plugin\Functions\sanitizeTableFieldValue;

use const MyShowcase\Plugin\Core\TABLES_DATA;

class FolderEntriesRepository
{
    private const TABLE = 'myshowcase_folder_entries';

    public function __construct(
        private readonly DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database,
        private ?ShowcaseEntity $showcase = null,
    ) {
    }

    public function setShowcase(ShowcaseEntity $showcase): void
    {
        $this->showcase = $showcase;
    }

    public function membershipExists(int $folder_id, int $entry_id): bool
    {
        $row = $this->database->fetch_array(
            $this->database->simple_select(
                self::TABLE,
                'folder_entry_id',
                "folder_id='{$folder_id}' AND entry_id='{$entry_id}'",
                ['limit' => 1]
            )
        );

        return !empty($row);
    }

    public function countMembershipsForOwnerEntry(int $showcase_id, int $owner_user_id, int $entry_id): int
    {
        $prefix = $this->database->table_prefix;

        $row = $this->database->fetch_array(
            $this->database->query(
                "SELECT COUNT(fe.folder_entry_id) AS total FROM {$prefix}" . self::TABLE . " fe " .
                "INNER JOIN {$prefix}myshowcase_folders f ON (f.folder_id=fe.folder_id) " .
                "WHERE f.showcase_id='{$showcase_id}' AND f.user_id='{$owner_user_id}' AND fe.entry_id='{$entry_id}'"
            )
        );

        return (int)($row['total'] ?? 0);
    }

    public function nextDisplayOrder(int $folder_id): int
    {
        $row = $this->database->fetch_array(
            $this->database->simple_select(
                self::TABLE,
                'MAX(display_order) AS max_order',
                "folder_id='{$folder_id}'"
            )
        );

        return (int)($row['max_order'] ?? 0) + 1;
    }

    public function insertMembership(int $folder_id, int $entry_id, int $display_order): int
    {
        $data = [
            'folder_id' => $folder_id,
            'entry_id' => $entry_id,
            'display_order' => $display_order,
            'dateline' => (new DateTime('@' . TIME_NOW))->format('Y-m-d H:i:s'),
        ];

        $insert = [];

        foreach ($data as $field_name => $value) {
            $insert[$field_name] = sanitizeTableFieldValue($value, TABLES_DATA[self::TABLE][$field_name]['type']);
        }

        return (int)$this->database->insert_query(
            self::TABLE,
            omitEmptyAutoIncrement($insert, TABLES_DATA[self::TABLE])
        );
    }

    public function deleteForEntry(int $showcase_id, int $entry_id): void
    {
        $prefix = $this->database->table_prefix;

        $this->database->write_query(
            "DELETE FROM {$prefix}" . self::TABLE .
            " WHERE entry_id='{$entry_id}' AND folder_id IN (" .
            "SELECT folder_id FROM {$prefix}myshowcase_folders WHERE showcase_id='{$showcase_id}'" .
            ')'
        );
    }

    /**
     * @return iterable<array>
     */
    public function listMemberships(int $folder_id, array|string $fields = 'folder_entry_id, entry_id, display_order', array $options = []): iterable
    {
        if (is_array($fields)) {
            $fields = implode(', ', $fields);
        }

        $options['order_by'] = $options['order_by'] ?? 'display_order, folder_entry_id';
        $query = $this->database->simple_select(self::TABLE, $fields, "folder_id='{$folder_id}'", $options);

        while ($row = $this->database->fetch_array($query)) {
            yield $row;
        }
    }

    public function updateMembership(int $folder_entry_id, array $data): void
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

        $this->database->update_query(self::TABLE, $update, "folder_entry_id='{$folder_entry_id}'");
    }

    public function membershipById(int $folder_entry_id, int $folder_id): array
    {
        return $this->database->fetch_array(
            $this->database->simple_select(
                self::TABLE,
                'folder_entry_id, folder_id, entry_id, display_order',
                "folder_entry_id='{$folder_entry_id}' AND folder_id='{$folder_id}'",
                ['limit' => 1]
            )
        ) ?: [];
    }

    public function deleteForFolder(int $folder_id): void
    {
        $this->database->delete_query(self::TABLE, "folder_id='{$folder_id}'");
    }

    public function deleteForShowcase(int $showcase_id): void
    {
        $prefix = $this->database->table_prefix;

        $this->database->write_query(
            "DELETE FROM {$prefix}" . self::TABLE .
            " WHERE folder_id IN (SELECT folder_id FROM {$prefix}myshowcase_folders WHERE showcase_id='{$showcase_id}')"
        );
    }

    public function deleteMembership(int $folder_id, int $entry_id): void
    {
        $this->database->delete_query(
            self::TABLE,
            "folder_id='{$folder_id}' AND entry_id='{$entry_id}'"
        );
    }
}