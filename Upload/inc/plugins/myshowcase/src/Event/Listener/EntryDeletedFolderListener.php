<?php

declare(strict_types=1);

namespace MyShowcase\Event\Listener;

use MyShowcase\Event\Event\EntryDeletedEvent;
use MyShowcase\Repository\FolderEntriesRepository;
use MyShowcase\ShowcaseContext;

/** Removes folder memberships when an entry is permanently deleted. */
readonly class EntryDeletedFolderListener
{
    public function __construct(
        private ShowcaseContext $context,
    ) {
    }

    public function __invoke(EntryDeletedEvent $event): void
    {
        (new FolderEntriesRepository($this->context->database))->deleteForEntry(
            $event->getShowcaseID(),
            $event->getEntryID()
        );
    }
}