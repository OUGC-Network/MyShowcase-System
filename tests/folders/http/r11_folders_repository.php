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

    public function reorderWritesApplied(): int
    {
        return $this->reorderUpdateCalls;
    }

    public function enableReorderAbortOnSecondWrite(): void
    {
        $this->abortOnSecondReorderWrite = true;
        $this->reorderUpdateCalls = 0;
    }

    public function updateFolder(int $folder_id, array $data): void
    {
        if ($this->abortOnSecondReorderWrite) {
            if ($this->reorderUpdateCalls === 0) {
                parent::updateFolder($folder_id, $data);
                ++$this->reorderUpdateCalls;

                return;
            }

            throw new RuntimeException('R11 test-only controlled reorder failure.');
        }

        parent::updateFolder($folder_id, $data);
    }
}