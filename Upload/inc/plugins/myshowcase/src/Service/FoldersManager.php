<?php

declare(strict_types=1);

namespace MyShowcase\Service;

use MyShowcase\Enum\FolderVisibilities;
use MyShowcase\Repository\FolderEntriesRepository;
use MyShowcase\Repository\FoldersRepository;
use MyShowcase\ShowcaseContext;
/**
 * Domain operations for flat folders and folder-entry memberships (Batch 1: persistence only).
 */
class FoldersManager
{
    private const NAME_MAX = 120;

    private const DESCRIPTION_MAX = 500;

    private FoldersRepository $folders;

    private FolderEntriesRepository $entries;

    public function __construct(
        private readonly ShowcaseContext $context,
    ) {
        $this->folders = new FoldersRepository($this->context->database, $this->context->showcase);
        $this->entries = new FolderEntriesRepository($this->context->database, $this->context->showcase);
    }

    public function createFolder(int $owner_user_id, string $name, string $description = '', int $visibility = FolderVisibilities::Public): int|false
    {
        $showcase_id = (int)$this->context->showcase->showcase_id;

        if (!$this->validateOwnerAndShowcase($showcase_id, $owner_user_id)) {
            return false;
        }

        $name = trim($name);

        if ($name === '' || strlen($name) > self::NAME_MAX) {
            return false;
        }

        if (strlen($description) > self::DESCRIPTION_MAX || !FolderVisibilities::isValid($visibility)) {
            return false;
        }

        return $this->withShowcaseLock(
            $showcase_id,
            function (array $settings) use ($showcase_id, $owner_user_id, $name, $description, $visibility): int|false {
                $max = (int)($settings['folders_max_per_user'] ?? 0);

                if ($max > 0 && $this->folders->countForOwner($showcase_id, $owner_user_id) >= $max) {
                    return false;
                }

                $public_id = $this->folders->generateUniquePublicId();
                $display_order = $this->folders->nextDisplayOrder($showcase_id, $owner_user_id);
                $now = $this->folders->now();

                return $this->folders->insertFolder([
                    'public_id' => $public_id,
                    'showcase_id' => $showcase_id,
                    'user_id' => $owner_user_id,
                    'name' => $name,
                    'description' => $description,
                    'visibility' => $visibility,
                    'password' => '',
                    'display_order' => $display_order,
                    'dateline' => $now,
                    'update_dateline' => $now,
                ]);
            }
        );
    }

    public function updateFolderMetadata(
        int $folder_id,
        int $owner_user_id,
        string $name,
        string $description,
        int $visibility
    ): bool {
        $folder = $this->folders->queryFolder(
            ["folder_id='{$folder_id}'", "showcase_id='{$this->context->showcase->showcase_id}'", "user_id='{$owner_user_id}'"]
        );

        if ($folder === []) {
            return false;
        }

        $name = trim($name);

        if ($name === '' || strlen($name) > self::NAME_MAX || strlen($description) > self::DESCRIPTION_MAX
            || !FolderVisibilities::isValid($visibility)) {
            return false;
        }

        $this->folders->updateFolder($folder_id, [
            'name' => $name,
            'description' => $description,
            'visibility' => $visibility,
            'update_dateline' => $this->folders->now(),
        ]);

        return true;
    }

  /**
   * Deletes a folder and its memberships only.
   */
    public function deleteFolder(int $folder_id, int $owner_user_id): bool
    {
        $showcase_id = (int)$this->context->showcase->showcase_id;

        return $this->withShowcaseLock(
            $showcase_id,
            function (array $_settings) use ($folder_id, $owner_user_id, $showcase_id): bool {
                $folder = $this->folders->queryFolder(
                    [
                        "folder_id='{$folder_id}'",
                        "showcase_id='{$showcase_id}'",
                        "user_id='{$owner_user_id}'",
                    ],
                    'folder_id'
                );

                if ($folder === []) {
                    return false;
                }

                $this->entries->deleteForFolder($folder_id);
                $this->folders->deleteFolder($folder_id);

                return true;
            }
        );
    }

    public function addEntryToFolder(int $folder_id, int $entry_id): bool
    {
        $showcase_id = (int)$this->context->showcase->showcase_id;

        return $this->withShowcaseLock(
            $showcase_id,
            function (array $settings) use ($folder_id, $entry_id, $showcase_id): bool {
                $folder = $this->folders->queryFolder(
                    ["folder_id='{$folder_id}'", "showcase_id='{$showcase_id}'"],
                    'folder_id, user_id, showcase_id'
                );

                if ($folder === [] || !$this->entryExists($showcase_id, $entry_id)) {
                    return false;
                }

                if ($this->entries->membershipExists($folder_id, $entry_id)) {
                    return false;
                }

                $owner_id = (int)$folder['user_id'];

                if (empty($settings['folders_multiple_membership'])
                    && $this->entries->countMembershipsForOwnerEntry($showcase_id, $owner_id, $entry_id) > 0) {
                    return false;
                }

                $this->entries->insertMembership($folder_id, $entry_id, $this->entries->nextDisplayOrder($folder_id));

                return true;
            }
        );
    }

    /**
     * @param int[] $folder_ids folder_id values in the desired order for one owner
     */
    public function reorderFolders(array $folder_ids, int $owner_user_id): bool
    {
        $showcase_id = (int)$this->context->showcase->showcase_id;

        if ($folder_ids === []) {
            return true;
        }

        return $this->withShowcaseLock(
            $showcase_id,
            function (array $_settings) use ($folder_ids, $owner_user_id, $showcase_id): bool {
                $display_order = 0;

                foreach ($folder_ids as $folder_id) {
                    $folder_id = (int)$folder_id;

                    $folder = $this->folders->queryFolder(
                        [
                            "folder_id='{$folder_id}'",
                            "showcase_id='{$showcase_id}'",
                            "user_id='{$owner_user_id}'",
                        ],
                        'folder_id'
                    );

                    if ($folder === []) {
                        return false;
                    }

                    $this->folders->updateFolder($folder_id, ['display_order' => $display_order++]);
                }

                return true;
            }
        );
    }

    public function removeEntryFromFolder(int $folder_id, int $entry_id): bool
    {
        if (!$this->entries->membershipExists($folder_id, $entry_id)) {
            return false;
        }

        $this->entries->deleteMembership($folder_id, $entry_id);

        return true;
    }

    public function getFolderByPublicId(string $public_id): array
    {
        $escaped = $this->context->database->escape_string($public_id);

        return $this->folders->queryFolder([
            "public_id='{$escaped}'",
            "showcase_id='{$this->context->showcase->showcase_id}'",
        ]);
    }

    private function validateOwnerAndShowcase(int $showcase_id, int $owner_user_id): bool
    {
        return $owner_user_id > 0
            && $this->folders->userExists($owner_user_id)
            && $this->folders->showcaseExists($showcase_id);
    }

    private function entryExists(int $showcase_id, int $entry_id): bool
    {
        if ($entry_id <= 0) {
            return false;
        }

        $table = 'myshowcase_data' . $showcase_id;

        if (!$this->context->database->table_exists($table)) {
            return false;
        }

        $row = $this->context->database->fetch_array(
            $this->context->database->simple_select($table, 'entry_id', "entry_id='{$entry_id}'", ['limit' => 1])
        );

        return !empty($row);
    }

    /** Exposed for concurrency tests and lifecycle hooks. */
    public function foldersRepository(): FoldersRepository
    {
        return $this->folders;
    }

    public function folderEntriesRepository(): FolderEntriesRepository
    {
        return $this->entries;
    }

    /**
     * @template T
     * @param callable(array): T $callback
     * @return T
     */
    private function withShowcaseLock(int $showcase_id, callable $callback): mixed
    {
        $this->folders->begin();

        try {
            $this->folders->lockShowcaseConfig($showcase_id);
            $settings = $this->folders->readFolderSettings($showcase_id);
            $result = $callback($settings);
            $this->folders->commit();

            return $result;
        } catch (\Throwable $exception) {
            $this->folders->rollback();

            throw $exception;
        }
    }
}