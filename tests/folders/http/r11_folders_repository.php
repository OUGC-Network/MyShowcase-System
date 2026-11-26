<?php

declare(strict_types=1);

namespace MyShowcase\Tests\Folders\Http;

use MyShowcase\Repository\FoldersRepository;
use RuntimeException;

/**
 * Test-only FoldersRepository used by the R11 ownership fixture (not production).
 */
class R11AbortingFoldersRepository extends FoldersRepository
{
    private int $reorderUpdateCalls = 0;

    private bool $abortOnSecondReorderWrite = false;

    private ?int $firstReorderDisplayOrder = null;

    private ?int $firstReorderObservedOnConnection = null;

    public function reorderWritesApplied(): int
    {
        return $this->reorderUpdateCalls;
    }

    public function firstReorderDisplayOrder(): ?int
    {
        return $this->firstReorderDisplayOrder;
    }

    public function firstReorderObservedOnConnection(): ?int
    {
        return $this->firstReorderObservedOnConnection;
    }

    public function enableReorderAbortOnSecondWrite(): void
    {
        $this->abortOnSecondReorderWrite = true;
        $this->reorderUpdateCalls = 0;
        $this->firstReorderDisplayOrder = null;
        $this->firstReorderObservedOnConnection = null;
    }

    public function updateFolder(int $folder_id, array $data): void
    {
        if ($this->abortOnSecondReorderWrite) {
            if ($this->reorderUpdateCalls === 0) {
                parent::updateFolder($folder_id, $data);
                $this->firstReorderDisplayOrder = isset($data['display_order']) ? (int)$data['display_order'] : null;
                $row = $this->queryFolder(["folder_id='{$folder_id}'"], 'display_order');
                $this->firstReorderObservedOnConnection = isset($row['display_order']) ? (int)$row['display_order'] : null;
                ++$this->reorderUpdateCalls;

                return;
            }

            throw new RuntimeException('R11 test-only controlled reorder failure.');
        }

        parent::updateFolder($folder_id, $data);
    }
}