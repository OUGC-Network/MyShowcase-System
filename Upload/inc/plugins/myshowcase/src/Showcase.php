<?php
/**
 * MyShowcase Plugin for MyBB - Main Plugin
 * Copyright 2012 CommunityPlugins.com, All Rights Reserved
 *
 * Website: https://github.com/Sama34/MyShowcase-System
 * Version 2.5.2
 * License: Creative Commons Attribution-NonCommerical ShareAlike 3.0
 * http://creativecommons.org/licenses/by-nc-sa/3.0/legalcode
 * File: \inc\plugins\myshowcase.php
 *
 */

declare(strict_types=1);

namespace MyShowcase;

use datacache;
use DB_MySQLi;
use DB_PgSQL;
use DB_SQLite;
use MyBB;
use MyLanguage;
use MyShowcase\Collection\Collection;
use MyShowcase\Entity\CustomFieldEntity;
use MyShowcase\Entity\ShowcaseEntity;
use MyShowcase\Entity\UserEntity;
use MyShowcase\Enum\CacheDataTypes;
use MyShowcase\Event\Event\EntryDeletedEvent;
use MyShowcase\Event\EventDispatcher;
use MyShowcase\Event\Listener\EntryDeletedAttachmentListener;
use MyShowcase\Event\Listener\EntryDeletedCommentListener;
use MyShowcase\Event\Listener\EntryDeletedFolderListener;
use MyShowcase\Event\Listener\EntryDeletedSubscriptionListener;
use MyShowcase\Repository\AccessLogsRepository;
use MyShowcase\Repository\AttachmentsRepository;
use MyShowcase\Repository\CommentsRepository;
use MyShowcase\Repository\EntriesRepository;
use MyShowcase\Repository\ModeratorsRepository;
use MyShowcase\Repository\PermissionsRepository;
use MyShowcase\Repository\ShowcasesRepository;
use MyShowcase\Repository\SubscriptionsRepository;
use MyShowcase\Routing\Routing;
use MyShowcase\Service\AttachmentsManager;
use MyShowcase\Service\CacheManager;
use MyShowcase\Service\CommentsManager;
use MyShowcase\Service\EntriesManager;
use MyShowcase\Service\FoldersManager;
use MyShowcase\Service\ReleasesManager;
use MyShowcase\Service\RenderManager;
use MyShowcase\Service\UsersManager;
use MyShowcase\Repository\ReleasesRepository;
use MysqlPdoDbDriver;
use PostgresPdoDbDriver;
use RuntimeException;

use function MyShowcase\Plugin\Functions\hooksRun;
use function MyShowcase\Plugin\Functions\sanitizeTableFieldValue;

use const MyShowcase\Plugin\Core\GUEST_GROUP_ID;
use const MyShowcase\Plugin\Core\TABLES_DATA;

class Showcase
{
    public Routing $routing;
    public EventDispatcher $event_dispatcher;
    public CacheManager $cache_manager;
    public UsersManager $users_manager;
    public EntriesManager $entries_manager;
    public FoldersManager $folders_manager;
    public CommentsManager $comments_manager;
    public AttachmentsManager $attachments_manager;
    public ReleasesManager $releases_manager;
    public ReleasesRepository $releases_repository;
    public RenderManager $render_manager;
    public ShowcasesRepository $showcases_repository;
    public AccessLogsRepository $access_logs_repository;
    public ModeratorsRepository $moderators_repository;
    public EntriesRepository $entries_repository;
    public SubscriptionsRepository $subscriptions_repository;
    public CommentsRepository $comments_repository;
    public AttachmentsRepository $attachments_repository;
    public PermissionsRepository $permissions_repository;
    /** @var Collection<int, CustomFieldEntity> */
    public Collection $custom_fields_collection;
    /** @var Collection<int, CustomFieldEntity> Alias of custom_fields_collection for existing consumers. */
    public Collection $custom_fields;
    public readonly UserEntity $current_user;
    public ?ShowcaseEntity $showcase = null;
    /** Cached config row for the selected showcase (same source as ShowcaseEntity construction). */
    public array $config = [];
    public array $collection_fields = [];
    public array $attachment_types = [];
    public bool $data_table_exists;

    private array $tables_data;
    private array $groupPermissionsCache = [];
    private array $parser_options = [
        'filter_badwords' => true,
        'highlight' => '',
        'nl2br' => true,
    ];

    public function __construct(
        public readonly DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database,
        public readonly MyBB $mybb,
        public readonly datacache $cache,
        public readonly MyLanguage $language,
        public readonly ?int $showcase_id = null,
        public ?string $route_identifier = null,
    ) {
        $this->tables_data = TABLES_DATA;

        $this->composeInfrastructure();

        $this->resolveRouteIdentifier();
        $this->loadShowcaseConfig();

        if (empty($this->showcase)) {
            throw new RuntimeException('The MyShowcase System does not exist.');
        }

        $this->initializeRepositories();

        $this->data_table_exists = $this->database->table_exists(
            'myshowcase_data' . $this->showcase->showcase_id
        );

        $this->initializeCurrentUser();
        $this->composeDomainServices();
        $this->configureParserOptions();
        $this->initializeCollection();
        $this->registerBinaryFields();
        $this->registerEntryDeletedListeners();

        $this->attachment_types = $this->cache_manager->get(
            CacheDataTypes::AttachmentTypes
        )[$this->showcase->showcase_id] ?? [];

        $page = $this->mybb->get_input('page', MyBB::INPUT_INT);
        $this->mybb->input['page'] = $page > 0 ? $page : 1;

        hooksRun('system_showcase_construct_end', $this);
    }

  /** Host-owned collaborators and routing prior to showcase selection. */
    private function composeInfrastructure(): void
    {
        $this->event_dispatcher = new EventDispatcher();
        $repositoryEntity = new ShowcaseEntity();

        $this->showcases_repository = new ShowcasesRepository(
            $this->database,
            $this->event_dispatcher,
            $repositoryEntity
        );
        $this->access_logs_repository = new AccessLogsRepository(
            $this->database,
            $this->event_dispatcher,
            $repositoryEntity
        );
        $this->moderators_repository = new ModeratorsRepository(
            $this->database,
            $this->event_dispatcher,
            $repositoryEntity
        );
        $this->entries_repository = new EntriesRepository($this->database, $this->mybb, $repositoryEntity);
        $this->subscriptions_repository = new SubscriptionsRepository(
            $this->database,
            $this->mybb,
            $repositoryEntity
        );
        $this->comments_repository = new CommentsRepository($this->database, $repositoryEntity);
        $this->attachments_repository = new AttachmentsRepository($this->database, $repositoryEntity);
        $this->permissions_repository = new PermissionsRepository($this->database, $repositoryEntity);

        $this->cache_manager = new CacheManager($this->database, $this->cache);
        $this->custom_fields_collection = new Collection();
        $this->custom_fields = $this->custom_fields_collection;

        $this->routing = new Routing($this);
    }

    /** Domain managers that require the selected showcase and current user. */
    private function composeDomainServices(): void
    {
        $showcase = $this->showcase;
        if ($showcase === null) {
            throw new RuntimeException('The MyShowcase System does not exist.');
        }

        $this->entries_manager = new EntriesManager($this);
        $this->folders_manager = new FoldersManager($this->database, $showcase);
        $this->comments_manager = new CommentsManager($this);
        $this->attachments_manager = new AttachmentsManager($this);
        $this->releases_repository = new ReleasesRepository($this->database, $showcase);
        $this->releases_manager = new ReleasesManager($this);
        $this->render_manager = new RenderManager($this);
    }

    private function resolveRouteIdentifier(): void
    {
        if ($this->route_identifier !== null || $this->showcase_id !== null) {
            return;
        }

        $fromRequest = $this->routing->routeIdentifier();
        if ($fromRequest !== false) {
            $this->route_identifier = $fromRequest;
        }
    }

    private function loadShowcaseConfig(): void
    {
        foreach ($this->cache_manager->get(CacheDataTypes::Config) as $showcase_id => $showcase_data) {
            if ($this->route_identifier === null && $this->showcase_id !== $showcase_id) {
                continue;
            }

            if ($this->route_identifier !== null && $this->route_identifier !== $showcase_data['route_identifier']) {
                continue;
            }

            $this->config = $showcase_data;
            $this->showcase = new ShowcaseEntity(...$showcase_data);
            $this->route_identifier = $showcase_data['route_identifier'];

            break;
        }
    }

    private function initializeRepositories(): void
    {
        $showcase = $this->showcase;

        $this->showcases_repository->setShowcase($showcase);
        $this->access_logs_repository->setShowcase($showcase);
        $this->moderators_repository->setShowcase($showcase);
        $this->entries_repository->setShowcase($showcase);
        $this->subscriptions_repository->setShowcase($showcase);
        $this->comments_repository->setShowcase($showcase);
        $this->attachments_repository->setShowcase($showcase);
        $this->permissions_repository->setShowcase($showcase);
    }

    private function initializeCurrentUser(): void
    {
        $showcase = $this->showcase;
        if ($showcase === null) {
            throw new RuntimeException('The MyShowcase System does not exist.');
        }

        $this->users_manager = new UsersManager($this->database, $showcase, $this->permissions_repository);
        $this->users_manager->addUser($this->mybb->user);
        $currentUser = $this->users_manager->getUserByID(
            (int)$this->mybb->user['uid']
        );

        if ($currentUser === false) {
            throw new RuntimeException('The current MyBB session user could not be resolved.');
        }

        $this->current_user = $currentUser;
    }

    private function configureParserOptions(): void
    {
        $showcase = $this->showcase;

        $this->parser_options = array_merge($this->parser_options, [
            'allow_html' => !empty($showcase->parser_allow_html_in_entries),
            'allow_mycode' => !empty($showcase->parser_allow_mycode_in_entries),
            'allow_smilies' => !empty($showcase->parser_allow_smiles_in_entries),
            'allow_imgcode' => !empty($showcase->parser_allow_image_code_in_entries),
            'allow_videocode' => !empty($showcase->parser_allow_video_code_in_entries),
            'me_username' => '',
            'filter_badwords' => true,
            'shorten_urls' => false,
            'highlight' => false,
        ]);
    }

    private function initializeCollection(): void
    {
        if (!$this->showcase->collection_id) {
            return;
        }

        $this->collection_fields = $this->cache_manager->get(
            CacheDataTypes::Fields
        )[$this->showcase->collection_id] ?? [];

        foreach ($this->collection_fields as $field_id => $field_definition) {
            if (!$field_definition['is_enabled']) {
                unset($this->collection_fields[$field_id]);
            }
        }

        // The field labels of the collection (myshowcase_collection_field_{key}), when its language file exists.
        $this->language->load('myshowcase_fs' . $this->showcase->collection_id, true, true);

        $this->buildCustomFields();
    }

    private function registerBinaryFields(): void
    {
        $showcase_id = $this->showcase->showcase_id;

        $this->mybb->binary_fields['myshowcase_data' . $showcase_id]['ipaddress'] = true;
        $this->mybb->binary_fields['myshowcase_access_logs']['ipaddress'] = true;

        // The other tables with a binary address take the same insert path. Without the flag MyBB quotes the expression
        // escape_binary() returns: PostgreSQL refuses the insert of an attachment, and MySQL stores the text X' in the column.
        $this->mybb->binary_fields['myshowcase_attachments']['ipaddress'] = true;
        $this->mybb->binary_fields['myshowcase_attachments_download_logs']['ipaddress'] = true;
        $this->mybb->binary_fields['myshowcase_comments']['ipaddress'] = true;
        $this->mybb->binary_fields['myshowcase_releases']['ipaddress'] = true;
    }

    /** What belongs to an entry is removed in one place, whichever path deleted the entry. */
    private function registerEntryDeletedListeners(): void
    {
        foreach (
            [
                new EntryDeletedCommentListener($this->comments_repository),
                new EntryDeletedAttachmentListener($this->attachments_repository),
                new EntryDeletedSubscriptionListener($this->subscriptions_repository),
                new EntryDeletedFolderListener($this->database),
            ] as $listener
        ) {
            $this->event_dispatcher->addListener(EntryDeletedEvent::NAME, $listener);
        }
    }

    public function newInstance(?int $showcase_id = null, ?string $route_identifier = null): self
    {
        return new self(
            $this->database,
            $this->mybb,
            $this->cache,
            $this->language,
            $showcase_id,
            $route_identifier,
        );
    }

    private function buildCustomFields(): void
    {
        $fields = $this->cache_manager->get(
            CacheDataTypes::Fields
        )[$this->showcase->collection_id] ?? [];

        foreach ($fields as $field_id => $field_definition) {
            $this->custom_fields_collection[$field_id] = new CustomFieldEntity(...$field_definition);
        }
    }

    /**
     * Returns merged group permissions for the given group, with showcase-specific overrides applied.
     */
    public function groupPermissionsGet(int $groupID = GUEST_GROUP_ID): array
    {
        $cacheKey = $this->showcase->showcase_id . ':' . $groupID;

        if (isset($this->groupPermissionsCache[$cacheKey])) {
            return $this->groupPermissionsCache[$cacheKey];
        }

        $dataFields = TABLES_DATA['myshowcase_permissions'];
        $hookArguments = ['dataFields' => &$dataFields];
        hooksRun('admin_user_groups_edit_graph_start', $hookArguments);

        $permissions = $this->buildDefaultGroupPermissions($dataFields);
        $permissions = $this->applyUsergroupPermissions($permissions, $dataFields, $groupID);
        $permissions = $this->applyShowcasePermissionOverrides($permissions, $groupID);

        $this->groupPermissionsCache[$cacheKey] = $permissions;

        return $this->groupPermissionsCache[$cacheKey];
    }

    private function buildDefaultGroupPermissions(array $dataFields): array
    {
        // TABLES_DATA does not flag permission columns, so every column that is not a row identifier is one.
        $identifierFields = ['permission_id', 'showcase_id', 'group_id', 'moderator_id', 'user_id'];

        $permissions = [];

        foreach ($dataFields as $key => $field) {
            if (in_array($key, $identifierFields, true)) {
                continue;
            }

            $permissions[$key] = $field['default'];
        }

        return $permissions;
    }

    private function applyUsergroupPermissions(array $permissions, array $dataFields, int $groupID): array
    {
        // The usergroups cache is keyed by group id, and each row can also carry numeric keys (SQLite), so the
        // row is read by the myshowcase_ column name of each permission instead of being looped over.
        $usergroupsCache = $this->mybb->cache->read('usergroups') ?? [];

        $usergroup = $usergroupsCache[$groupID] ?? [];

        foreach ($dataFields as $permissionName => $field) {
            $columnName = "myshowcase_{$permissionName}";

            if (!array_key_exists($columnName, $usergroup)) {
                continue;
            }

            $permissions[$permissionName] = sanitizeTableFieldValue(
                $usergroup[$columnName],
                $field['type'] ?? ''
            );
        }

        return $permissions;
    }

    private function applyShowcasePermissionOverrides(array $permissions, int $groupID): array
    {
        $permissionsCache = $this->cache_manager->get(CacheDataTypes::Permissions);
        $showcaseOverrides = $permissionsCache[$this->showcase->showcase_id][$groupID] ?? [];

        if (!empty($showcaseOverrides)) {
            return array_merge($permissions, $showcaseOverrides);
        }

        return $permissions;
    }
}