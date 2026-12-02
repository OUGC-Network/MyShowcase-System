<?php

declare(strict_types=1);

namespace MyShowcase\Repository;

use DB_MySQLi;
use DB_PgSQL;
use DB_SQLite;
use MysqlPdoDbDriver;
use PostgresPdoDbDriver;
use MyShowcase\Enum\ContentStatuses;
use MyShowcase\Entity\ShowcaseEntity;

use function MyShowcase\Plugin\Functions\omitEmptyAutoIncrement;
use function MyShowcase\Plugin\Functions\sanitizeTableFieldValue;

use const MyShowcase\Plugin\Core\TABLES_DATA;

class ReleasesRepository
{
    private const TABLE = 'myshowcase_releases';

    public function __construct(
        private readonly DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database,
        private readonly ?ShowcaseEntity $showcase = null,
    ) {
    }

  /** @return array<string, mixed>|null */
    public function getById(int $releaseId): ?array
    {
        $query = $this->database->simple_select(
            self::TABLE,
            '*',
            "release_id='{$releaseId}'",
            ['limit' => 1]
        );

        $row = $this->database->fetch_array($query);

        return $row ?: null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForEntry(
        int $showcaseId,
        int $entryId,
        bool $includeArchived,
        bool $includeDrafts,
    ): array {
        $where = [
            "showcase_id='{$showcaseId}'",
            "entry_id='{$entryId}'",
            "status='" . ContentStatuses::VisibleApproved . "'",
        ];

        if (!$includeDrafts) {
            $where[] = "is_draft='0'";
        }

        if (!$includeArchived) {
            $where[] = "is_archived='0'";
        }

        $query = $this->database->simple_select(
            self::TABLE,
            '*',
            implode(' AND ', $where),
            ['order_by' => 'published_at', 'order_dir' => 'DESC']
        );

        $rows = [];

        while ($row = $this->database->fetch_array($query)) {
            $rows[] = $row;
        }

        return $rows;
    }

  /** @return array<string, mixed>|null */
    public function defaultRelease(int $showcaseId, int $entryId, bool $includeArchived): ?array
    {
        $rows = $this->listForEntry($showcaseId, $entryId, $includeArchived, false);

        return $rows[0] ?? null;
    }

    public function insert(array $data): int
    {
        $definition = TABLES_DATA[self::TABLE];

        foreach ($definition as $column => $fieldDefinition) {
            if (!is_array($fieldDefinition) || empty($fieldDefinition['type'])) {
                continue;
            }

            if (array_key_exists($column, $data)) {
                $data[$column] = sanitizeTableFieldValue($data[$column], $fieldDefinition['type']);
            }
        }

        omitEmptyAutoIncrement($data, $definition);

        $this->database->insert_query(self::TABLE, $data);

        return (int)$this->database->insert_id();
    }

    public function incrementDownloads(int $releaseId): void
    {
        $prefix = $this->database->table_prefix;

        $this->database->write_query(
            "UPDATE {$prefix}" . self::TABLE .
            " SET downloads=downloads+1 WHERE release_id='{$releaseId}'"
        );
    }

    public function updateStatus(int $releaseId, int $status, ?int $publishedAt): void
    {
        $data = ['status' => $status];

        if ($publishedAt !== null) {
            $data['published_at'] = new \DateTime('@' . $publishedAt);
        }

        $this->database->update_query(self::TABLE, $data, "release_id='{$releaseId}'");
    }

    public function setArchived(int $releaseId, bool $archived): void
    {
        $this->database->update_query(
            self::TABLE,
            ['is_archived' => $archived ? 1 : 0],
            "release_id='{$releaseId}'"
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getFilesForRelease(int $releaseId): array
    {
        $query = $this->database->simple_select(
            'myshowcase_attachments',
            '*',
            "release_id='{$releaseId}'",
            ['order_by' => 'attachment_id']
        );

        $rows = [];

        while ($row = $this->database->fetch_array($query)) {
            $rows[] = $row;
        }

        return $rows;
    }

    public function updateRelease(int $releaseId, array $data): void
    {
        $definition = TABLES_DATA[self::TABLE];

        foreach ($data as $column => $value) {
            if (!isset($definition[$column])) {
                unset($data[$column]);

                continue;
            }

            $data[$column] = sanitizeTableFieldValue($value, $definition[$column]['type']);
        }

        if ($data !== []) {
            $this->database->update_query(self::TABLE, $data, "release_id='{$releaseId}'");
        }
    }
}