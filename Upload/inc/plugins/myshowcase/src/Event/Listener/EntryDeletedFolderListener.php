<?php

declare(strict_types=1);

namespace MyShowcase\Event\Listener;

use DB_MySQLi;
use DB_PgSQL;
use DB_SQLite;
use MyShowcase\Event\Event\EntryDeletedEvent;
use MyShowcase\Repository\FoldersRepository;
use MysqlPdoDbDriver;
use PostgresPdoDbDriver;

/** Removes folder memberships when an entry is permanently deleted. */
readonly class EntryDeletedFolderListener
{
    public function __construct(
        private DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database,
    ) {
    }

    public function __invoke(EntryDeletedEvent $event): void
    {
        (new FoldersRepository($this->database))->deleteForEntryWithShowcaseLock(
            $event->getShowcaseID(),
            $event->getEntryID()
        );
    }
}