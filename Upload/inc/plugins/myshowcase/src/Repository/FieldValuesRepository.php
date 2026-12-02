<?php

declare(strict_types=1);

namespace MyShowcase\Repository;

use DB_MySQLi;
use DB_PgSQL;
use DB_SQLite;
use MysqlPdoDbDriver;
use PostgresPdoDbDriver;
use MyShowcase\Service\SchemaManager;

use function MyShowcase\Plugin\Functions\showcaseDataTableFieldExists;

/**
 * Rows of myshowcase_field_values: the selected values of the multiple-choice fields (decision D61). One row per entry, field
 * and value, keyed by the option's value_id (decisions D108 and D128). The rows are the authority of the values; the entry
 * column of the field keeps a cache of them (see cacheOf()), written in the same transaction, which is never read for
 * permissions, validation, filtering or export.
 *
 * Transactions are sent as raw statements, as ImportTransaction does: MyBB has no transaction API on any engine.
 */
class FieldValuesRepository
{
    /**
     * The separator of the cache. A value_id is a whole number (the ACP and the JSON file set it so), so it never contains
     * this character and the cache can be split without ambiguity.
     */
    public const CACHE_DELIMITER = ',';

    private const TABLE = 'myshowcase_field_values';

    private const BEGIN = [
        SchemaManager::ENGINE_MYSQL => 'START TRANSACTION',
        SchemaManager::ENGINE_PGSQL => 'BEGIN',
        SchemaManager::ENGINE_SQLITE => 'BEGIN',
    ];

    public function __construct(
        private readonly DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database,
    ) {
    }

    /**
     * The cache of a list of value ids: the ids in the order given, joined by the delimiter. The caller passes them in the
     * option order of the field.
     *
     * @param string[] $value_ids
     */
    public static function cacheOf(array $value_ids): string
    {
        return implode(self::CACHE_DELIMITER, $value_ids);
    }

    /**
     * The value ids of a cache, in the order stored. An empty cache is no value.
     *
     * @return string[]
     */
    public static function valuesOfCache(string $cache): array
    {
        return $cache === '' ? [] : explode(self::CACHE_DELIMITER, $cache);
    }

    /**
     * Sort multi-value rows for card display: by field_values.display_order ascending when any is non-zero,
     * else by myshowcase_field_data.display_order (1-based in the ACP).
     *
     * @param list<array<string, mixed>> $rows Rows with field_data_id, display_order, option_display_order
     * @return list<string> field_data_id strings in display order
     */
    /**
     * Splits multi-value save data: cache and replace rows follow option display_order; display_order values stay submission order.
     *
     * @param list<array{value_id: string, submission_order: int, option_display_order: int, field_data_id: int}> $pairs
     * @return array{value_ids: list<string>, display_orders: list<int>, cache: string}
     */
    public static function alignMultiValueSaveRows(array $pairs): array
    {
        usort(
            $pairs,
            static fn(array $a, array $b): int => [(int)$a['option_display_order'], (int)$a['field_data_id']]
                <=> [(int)$b['option_display_order'], (int)$b['field_data_id']]
        );

        $value_ids = array_map(static fn(array $row): string => (string)$row['value_id'], $pairs);
        $display_orders = array_map(static fn(array $row): int => (int)$row['submission_order'], $pairs);

        return [
            'value_ids' => $value_ids,
            'display_orders' => $display_orders,
            'cache' => self::cacheOf($value_ids),
        ];
    }

    public static function sortFieldDataIdsForDisplay(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $allZero = true;

        foreach ($rows as $row) {
            if ((int)($row['display_order'] ?? 0) !== 0) {
                $allZero = false;

                break;
            }
        }

        if ($allZero) {
            usort(
                $rows,
                static fn(array $a, array $b): int => [(int)($a['option_display_order'] ?? 0), (int)($a['field_data_id'] ?? 0)]
                    <=> [(int)($b['option_display_order'] ?? 0), (int)($b['field_data_id'] ?? 0)]
            );
        } else {
            usort(
                $rows,
                static fn(array $a, array $b): int => [(int)($a['display_order'] ?? 0), (int)($a['field_data_id'] ?? 0)]
                    <=> [(int)($b['display_order'] ?? 0), (int)($b['field_data_id'] ?? 0)]
            );
        }

        return array_map(
            static fn(array $row): string => (string)($row['field_data_id'] ?? $row['value_id'] ?? ''),
            $rows
        );
    }

    /**
     * The value ids selected for one field of one entry, as the rows hold them.
     *
     * @return string[]
     */
    public function valuesOf(int $showcase_id, int $entry_id, int $field_id): array
    {
        $query = $this->database->simple_select(
            self::TABLE,
            'value_id',
            "showcase_id='{$showcase_id}' AND entry_id='{$entry_id}' AND field_id='{$field_id}'",
            ['order_by' => 'field_value_id']
        );

        $values = [];

        while ($row = $this->database->fetch_array($query)) {
            $values[] = (string)$row['value_id'];
        }

        return $values;
    }

    /**
     * Replaces the rows of one field of one entry with the given value ids. Callers run it inside begin()/commit().
     *
     * @param string[] $value_ids
     * @param list<int> $display_orders Same length as $value_ids; 1-based submission order when set.
     */
    public function replace(int $showcase_id, int $entry_id, int $field_id, array $value_ids, array $display_orders = []): void
    {
        $this->database->delete_query(
            self::TABLE,
            "showcase_id='{$showcase_id}' AND entry_id='{$entry_id}' AND field_id='{$field_id}'"
        );

        foreach ($value_ids as $index => $value_id) {
            $this->database->insert_query(self::TABLE, [
                'showcase_id' => $showcase_id,
                'entry_id' => $entry_id,
                'field_id' => $field_id,
                'value_id' => $this->database->escape_string((string)$value_id),
                'display_order' => (int)($display_orders[$index] ?? 0),
            ]);
        }
    }

    /** Removes every value of an entry (the entry is deleted). */
    public function deleteForEntry(int $showcase_id, int $entry_id): void
    {
        $this->database->delete_query(self::TABLE, "showcase_id='{$showcase_id}' AND entry_id='{$entry_id}'");
    }

    /** Removes every value of a field (the field is deleted). */
    public function deleteForField(int $field_id): void
    {
        $this->database->delete_query(self::TABLE, "field_id='{$field_id}'");
    }

    /**
     * Removes the values that name one option of a field (the option is deleted), and rewrites the cache of every entry that
     * held it, so that the cache keeps equal to the rows (decision D61).
     */
    public function deleteForOption(int $field_id, string $value_id): void
    {
        $escaped = $this->database->escape_string($value_id);

        $affected = [];

        $query = $this->database->simple_select(self::TABLE, 'showcase_id, entry_id', "field_id='{$field_id}' AND value_id='{$escaped}'");

        while ($row = $this->database->fetch_array($query)) {
            $affected[(int)$row['showcase_id'] . ':' . (int)$row['entry_id']] = [(int)$row['showcase_id'], (int)$row['entry_id']];
        }

        $this->database->delete_query(self::TABLE, "field_id='{$field_id}' AND value_id='{$escaped}'");

        if ($affected === []) {
            return;
        }

        $field = $this->database->fetch_array($this->database->simple_select('myshowcase_fields', 'field_key', "field_id='{$field_id}'"));

        if (!$field) {
            return;
        }

        foreach ($affected as [$showcase_id, $entry_id]) {
            $this->rewriteCache($showcase_id, $entry_id, $field_id, (string)$field['field_key']);
        }
    }

    /**
     * Writes the cache of one field of one entry from its rows, in option order (decision D61).
     */
    public function rewriteCache(int $showcase_id, int $entry_id, int $field_id, string $field_key): void
    {
        // A field whose column is gone (a field being deleted, or never created on this showcase) has no cache to write.
        if (!showcaseDataTableFieldExists($showcase_id, $field_key)) {
            return;
        }

        $query = $this->database->query(
            "SELECT v.value_id FROM {$this->database->table_prefix}" . self::TABLE . " v " .
            "INNER JOIN {$this->database->table_prefix}myshowcase_field_data d ON (d.field_id=v.field_id AND d.value_id=v.value_id) " .
            "WHERE v.showcase_id='{$showcase_id}' AND v.entry_id='{$entry_id}' AND v.field_id='{$field_id}' " .
            'ORDER BY d.display_order, d.field_data_id'
        );

        $value_ids = [];

        while ($row = $this->database->fetch_array($query)) {
            $value_ids[] = (string)$row['value_id'];
        }

        $this->database->update_query(
            'myshowcase_data' . $showcase_id,
            [$field_key => $this->database->escape_string(self::cacheOf($value_ids))],
            "entry_id='{$entry_id}'"
        );
    }

    /** Removes every value of a showcase (the showcase is deleted). */
    public function deleteForShowcase(int $showcase_id): void
    {
        $this->database->delete_query(self::TABLE, "showcase_id='{$showcase_id}'");
    }

    /** Opens a transaction on the board's engine. */
    public function begin(): void
    {
        $this->database->write_query(self::BEGIN[SchemaManager::engine()] ?? self::BEGIN[SchemaManager::ENGINE_MYSQL]);
    }

    public function commit(): void
    {
        $this->database->write_query('COMMIT');
    }

    public function rollback(): void
    {
        $this->database->write_query('ROLLBACK');
    }
}
