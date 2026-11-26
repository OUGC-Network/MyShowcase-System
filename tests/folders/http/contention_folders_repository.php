<?php

declare(strict_types=1);

namespace MyShowcase\Tests\Folders\Http;

use MyShowcase\Entity\ShowcaseEntity;
use MyShowcase\Repository\FoldersRepository;
use RuntimeException;

/**
 * Test-only repository: holds an acquired showcase-config lock until the competing account
 * operation is observed (AC15 lock contention, not production).
 */
class ContentionFoldersRepository extends FoldersRepository
{
    public function __construct(
        $database,
        ?ShowcaseEntity $showcase,
        private readonly string $statePath,
        private readonly string $phase,
    ) {
        parent::__construct($database, $showcase);
    }

    public function lockShowcaseConfig(int $showcase_id): void
    {
        if (!$this->ownsTransaction()) {
            throw new RuntimeException('Contention fixture expected owned folder transaction before config lock.');
        }

        parent::lockShowcaseConfig($showcase_id);
        $settings = $this->readFolderSettings($showcase_id);

        \concurrency_contention_signal_config_lock_held($this->statePath, $this->phase, $showcase_id, $settings !== []);
        \concurrency_contention_hold_until_competitor_dispatch($this->statePath, $this->phase);
    }
}