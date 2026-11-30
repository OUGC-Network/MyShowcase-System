<?php

declare(strict_types=1);

namespace MyShowcase\Service;

use DB_MySQLi;
use DB_PgSQL;
use DB_SQLite;
use DefaultPage;
use Form;
use FormContainer;
use JetBrains\PhpStorm\NoReturn;
use MyBB;
use MyLanguage;
use MyShowcase\Container;
use MyShowcase\Entity\ShowcaseEntity;
use MyShowcase\Enum\CacheDataTypes;
use MyShowcase\Enum\FormTypes;
use MyShowcase\Enum\ModeratorPermissions;
use MyShowcase\Repository\AttachmentsRepository;
use MyShowcase\Repository\CommentsRepository;
use MyShowcase\Repository\EntriesRepository;
use MyShowcase\Repository\ModeratorsRepository;
use MyShowcase\Repository\ShowcasesRepository;
use MyShowcase\Security\PermissionsFactory;
use MyShowcase\Showcase;
use MyShowcase\Util\BuildShowcase;
use MyShowcase\Util\UrlUtil;
use MysqlPdoDbDriver;
use PopupMenu;
use PostgresPdoDbDriver;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use MyShowcase\Service\JsonSync\JsonLock;
use MyShowcase\Service\JsonSync\JsonSync;
use MyShowcase\Service\JsonSync\JsonUi;

use function MyShowcase\Admin\buildPermissionsRow;
use function MyShowcase\Admin\dbVerifyTables;
use function MyShowcase\Plugin\Functions\dataTableStructureGet;
use function MyShowcase\Plugin\Functions\collectionGet;
use function MyShowcase\Plugin\Functions\hooksRun;
use function MyShowcase\Plugin\Functions\loadLanguage;
use function MyShowcase\Plugin\Functions\showcaseDataTableDrop;
use function MyShowcase\Plugin\Functions\showcaseDataTableExists;
use function MyShowcase\Plugin\Functions\showcaseDelete;
use function MyShowcase\Plugin\Functions\showcaseGet;

use const MyShowcase\Plugin\Core\MODERATOR_TYPE_GROUP;
use const MyShowcase\Plugin\Core\MODERATOR_TYPE_USER;
use const MyShowcase\Plugin\Core\TABLES_DATA;

class AdminManager
{
    private ?Showcase $showcase = null;
    private CacheManager $cache_manager;
    private UrlUtil $url;
    private array $tabs;
    private int $showcase_id;
    private int $group_id;
    private int $permission_id;
    private array $showcase_input;
    private array $showcases_cache;
    private array $permissions_cache;
    private array $groups_cache;

    #[NoReturn]
    public function __construct(
        private readonly DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database,
        private readonly MyBB $mybb,
        private readonly MyLanguage $language,
        private readonly DefaultPage $page,
    ) {
        $this->url = new UrlUtil('index.php?module=myshowcase-summary');

        $this->tabs = [
            'myshowcase_admin_summary' => [
                'title' => $this->language->myshowcase_admin_summary,
                'link' => $this->url->build(),
                'description' => $this->language->myshowcase_admin_summary_description
            ],
            'myshowcase_admin_summary_new' => [
                'title' => $this->language->myshowcase_admin_summary_new,
                'link' => $this->url->build(['action' => 'create']),
                'description' => $this->language->myshowcase_admin_summary_new_description
            ],
        ];

        $this->showcase_id = $this->mybb->get_input('showcase_id', MyBB::INPUT_INT);

        $this->group_id = $this->mybb->get_input('group_id', MyBB::INPUT_INT);

        $this->permission_id = $this->mybb->get_input('permission_id', MyBB::INPUT_INT);

        $this->showcase_input = $this->mybb->get_input('showcase', MyBB::INPUT_ARRAY);

        $this->cache_manager = new CacheManager(
            $this->database,
            $this->mybb->cache,
            new ShowcaseEntity(showcase_id: $this->showcase_id)
        );

        $this->showcases_cache = $this->cache_manager->get(CacheDataTypes::Config);

        $this->permissions_cache = $this->cache_manager->get(CacheDataTypes::Permissions);

        $this->groups_cache = $this->mybb->cache->read('usergroups') ?? [];

        loadLanguage();

        $this->page->add_breadcrumb_item($this->language->myshowcase_system, $this->url->build());

        $this->page->add_breadcrumb_item($this->language->myshowcase_admin_summary, $this->url->build());

        if ($this->mybb->get_input('action') === 'update') {
            $this->tabs['myshowcase_admin_summary_edit'] = [
                'title' => $this->language->myshowcase_admin_summary_edit,
                'link' => $this->url->build(['action' => 'update', 'showcase_id' => $this->showcase_id]),
                'description' => $this->language->myshowcase_admin_summary_edit_description
            ];
        }

        $collectionObjects = (function (): array {
            return array_map(function ($collectionData) {
                return $collectionData['name'];
            }, $this->cache_manager->get(CacheDataTypes::Collections));
        })();

        $this->permissions_cache = $this->cache_manager->get(CacheDataTypes::Permissions);

        hooksRun('admin_summary_start');

        $this->page->extra_header .= <<<EOL
<style type="text/css">
    .user_settings_bit label {
        font-weight: normal;
    }
</style>
EOL;

        if ($this->mybb->get_input('action') === 'clear_permission') {
            $this->showcaseClearPermissions();
        } elseif ($this->mybb->get_input('action') === 'permissions') {
            $this->showcasePermissions();
        } elseif (in_array($this->mybb->get_input('action'), ['create', 'update'])) {
            $this->showcaseCreateUpdate();
        } elseif (in_array($this->mybb->get_input('action'), ['create_table', 'rebuild_table'])) {
            try {
                $this->showcaseTableCreateRebuild();
            } catch (\Exception $e) {
                flash_message($e->getMessage(), 'error');

                admin_redirect($this->tabs['myshowcase_admin_summary']['link']);
            }
        } elseif ($this->mybb->get_input('action') === 'drop_table') {
            $this->showcaseTableDrop();
        } elseif ($this->mybb->get_input('action') === 'delete') {
            $this->showcaseDelete();
        } else {
            $this->showcaseMain();
        }

        exit;
    }

    public function showcaseClearPermissions(): void
    {
        $showcase = (new BuildShowcase())->getShowcase($this->showcase_id);

        if (empty($showcase->context->showcase)) {
            flash_message($this->language->myshowcase_admin_error_invalid_showcase, 'error');

            admin_redirect($this->tabs['myshowcase_admin_summary']['link']);
        }

        $permission_data = $showcase->context->permissions_repository->queryPermission(["group_id='{$this->group_id}'"],
            'permission_id');

        if (isset($this->mybb->input['no']) || !$permission_data) {
            admin_redirect(
                $this->url->build(
                    ['action' => 'update', 'type' => 'permissions', 'showcase_id' => $this->showcase_id]
                ) . '#tab_permissions'
            );
        }

        hooksRun('admin_forum_management_clear_permission', $this);

        if ($this->mybb->request_method === 'post') {
            $showcase->context->permissions_repository->deletePermission($permission_data['permission_id']);

            hooksRun('admin_summary_clear_permissions_post');

            $this->cache_manager->update(CacheDataTypes::Permissions);

            flash_message($this->language->myshowcase_admin_summary_permissions_clear_success, 'success');

            admin_redirect(
                $this->url->build(
                    ['action' => 'update', 'type' => 'permissions', 'showcase_id' => $this->showcase_id]
                ) . '#tab_permissions'
            );
        } else {
            $this->page->output_confirm_action(
                $this->url->build(
                    [
                        'action' => 'clear_permission',
                        'showcase_id' => $this->showcase_id,
                        'permission_id' => $this->permission_id,
                        'my_post_key' => $this->mybb->post_code
                    ]
                ),
                $this->language->myshowcase_admin_summary_permissions_clear_confirm
            );
        }
    }

    public function showcasePermissions(): void
    {
        $showcase = (new BuildShowcase())->getShowcase($this->showcase_id);

        if (empty($showcase->context->showcase)) {
            flash_message($this->language->myshowcase_admin_error_invalid_showcase, 'error');

            admin_redirect($this->tabs['myshowcase_admin_summary']['link']);
        }

        hooksRun('admin_forum_management_permissions', $this);

        $group_permission_data = $showcase->context->permissions_repository->queryPermission(
            ["group_id='{$this->group_id}'"],
            array_keys(TABLES_DATA['myshowcase_permissions']),
        );

        $has_custom_permissions = true;

        if (empty($group_permission_data)) {
            $has_custom_permissions = false;

            $group_permission_data = $showcase->context->permissions_repository->queryPermission(
                ["group_id='{$this->group_id}'"],
                array_keys(TABLES_DATA['myshowcase_permissions']),
            );

            if ($group_permission_data) {
                $this->group_id = $group_permission_data['group_id'];
            }
        }

        if ($this->mybb->request_method === 'post') {
            $insert_data = [
                'group_id' => $this->group_id,
            ];

            $field_list = [];

            foreach (PermissionsFactory::$permission_options_map as $permission_name => $permission_definition) {
                if (empty($permission_definition['is_group_permission'])) {
                    continue;
                }

                if (isset($this->showcase_input[$permission_name])) {
                    switch ($permission_definition['input_type']) {
                        case FormTypes::Text:
                        case FormTypes::Select:
                            $insert_data[$permission_name] = $this->showcase_input[$permission_name];

                            break;
                        case FormTypes::YesNo:
                        case FormTypes::Number:
                            $insert_data[$permission_name] = (int)$this->showcase_input[$permission_name];

                            break;
                        case FormTypes::SelectMultipleGroups:
                            $insert_data[$permission_name] = (array)$this->showcase_input[$permission_name];

                            break;
                    }
                }
            }

            hooksRun('admin_forum_management_permissions_commit', $this);

            if ($has_custom_permissions) {
                $showcase->context->permissions_repository->updatePermission(
                    $insert_data,
                    (int)$group_permission_data['permission_id']
                );
            } else {
                $showcase->context->permissions_repository->insertPermission($insert_data);
            }

            $this->cache_manager->update(CacheDataTypes::Permissions);

            log_admin_action($this->showcase_id, $showcase->context->showcase->name);

            flash_message(
                $this->language->myshowcase_admin_summary_permissions_form_custom_permissions_success,
                'success'
            );

            admin_redirect(
                $this->url->build(
                    ['action' => 'update', 'showcase_id' => $this->showcase_id]
                ) . '#tab_permissions'
            );
        }

        $sub_tabs = [];

        $this->page->add_breadcrumb_item(
            $this->language->myshowcase_admin_summary_permissions_form_custom_permissions
        );

        $permissions_url = $this->url->build(
            [
                'action' => 'permissions',
                'showcase_id' => $this->showcase_id,
                'group_id' => $this->group_id
            ]
        );

        $sub_tabs['edit_permissions'] = [
            'title' => $this->language->myshowcase_admin_summary_permissions_form_custom_permissions,
            'link' => $permissions_url,
            'description' => $this->language->myshowcase_admin_summary_permissions_form_custom_permissions_description
        ];

        $this->page->output_header($this->language->myshowcase_admin_summary_permissions_form_custom_permissions);

        $this->page->output_nav_tabs($sub_tabs, 'edit_permissions');

        $permissions_url = $this->url->build(
            [
                'action' => 'permissions',
                'showcase_id' => $this->showcase_id,
                'group_id' => $this->group_id
            ]
        );

        $form = new Form($permissions_url, 'post');

        $field_list = [];

        foreach (PermissionsFactory::$permission_options_map as $permission_name => $permission_definition) {
            if (empty($permission_definition['is_group_permission'])) {
                continue;
            }

            $field_list[$permission_definition['category']][$permission_name] = $this->language->{'myshowcase_admin_permissions_' . $permission_name} ?? 'myshowcase_admin_permissions_' . $permission_name;
        }

        $tabs = [];

        foreach (array_keys($field_list) as $category) {
            $tabs[$category] = $this->language->{'myshowcase_admin_permissions_category_' . $category} ?? 'myshowcase_admin_permissions_category_' . $category;
        }

        $this->page->output_tab_control($tabs);

        foreach (array_keys($field_list) as $category) {
            echo "<div id=\"tab_" . $category . "\">\n";

            $form_container = new FormContainer(
                "\"" . htmlspecialchars_uni(
                    $this->groups_cache[$this->group_id]['title']
                ) . "\" " . $this->language->myshowcase_admin_summary_permissions_form_custom_permissions
            );

            $permissions_list = [];

            foreach ($field_list[$category] as $permission_name => $permission_title) {
                $permission_definition = PermissionsFactory::$permission_options_map[$permission_name];

                $permissions_list[] = buildPermissionsRow(
                    $this->mybb,
                    $form,
                    $this->language,
                    $permission_name,
                    $permission_definition,
                    '',
                    'myshowcase_admin_permissions',
                    true,
                    array_merge(
                        $group_permission_data,
                        $this->showcase_input
                    )
                );
            }

            $form_container->output_row(
                '',
                '',
                "<div class=\"forum_settings_bit\">" . implode(
                    "</div><div class=\"forum_settings_bit\">",
                    $permissions_list
                ) . '</div>'
            );

            $form_container->end();

            echo '</div>';
        }

        $form->output_submit_wrapper(
            [$form->generate_submit_button($this->language->myshowcase_admin_summary_permissions_form_save)]
        );

        $form->end();
    }

    private function showcaseCreateUpdate(): void
    {
        $is_create_page = $this->mybb->get_input('action') === 'create';

        if (!$is_create_page) {
            $showcase = (new BuildShowcase())->getShowcase($this->showcase_id);

            if (empty($showcase->context->showcase)) {
                flash_message($this->language->myshowcase_admin_error_invalid_showcase, 'error');

                admin_redirect($this->tabs['myshowcase_admin_summary']['link']);
            }
        }

        $error_messages = [];

        // The delete link of the moderator list is a GET link that carries my_post_key. It is answered here, before the
        // POST handling below, which a click on the link never reaches.
        if (isset($showcase) && $this->mybb->get_input('type') === 'delete' && $this->mybb->request_method !== 'post') {
            if (!verify_post_check($this->mybb->get_input('my_post_key'), true)) {
                flash_message($this->language->myshowcase_admin_error_invalid_post_key, 'error');

                admin_redirect($this->tabs['myshowcase_admin_summary']['link']);
            }

            $showcase->context->moderators_repository->deleteModerator(
                $this->mybb->get_input('moderator_id', MyBB::INPUT_INT)
            );

            $this->cache_manager->update(CacheDataTypes::Moderators);

            log_admin_action(
                ['showcase_id' => $this->showcase_id, 'type' => $this->mybb->get_input('type')]
            );

            flash_message(
                $this->language->myshowcase_admin_success_showcase_edit_moderator_delete,
                'success'
            );

            admin_redirect(
                $this->url->build(
                    ['action' => 'update', 'type' => 'moderators', 'showcase_id' => $this->showcase_id]
                ) . '#tab_moderators'
            );
        }

        if ($this->mybb->request_method === 'post') {
            if (!verify_post_check($this->mybb->get_input('my_post_key'), true)) {
                flash_message($this->language->myshowcase_admin_error_invalid_post_key, 'error');

                admin_redirect($this->tabs['myshowcase_admin_summary']['link']);
            }

            switch ($this->mybb->get_input('type')) {
                case 'general':
                case 'main':
                case 'parser':
                case 'entries':
                case 'comments':
                case 'attachments':
                case 'subscriptions':
                    if (!$is_create_page && $this->mybb->get_input('type') === 'general' &&
                        isset($this->mybb->input['json_file']) &&
                        $this->mybb->get_input('json_file') !== $showcase->context->showcase->json_file) {
                        flash_message(JsonUi::text('other_changes_not_saved'), 'error');

                        admin_redirect(
                            $this->mybb->get_input('json_file') === ''
                                ? JsonUi::url(['action' => 'detach', 'type' => 'showcase', 'id' => $this->showcase_id],
                                false)
                                : JsonUi::url([
                                'action' => 'preview',
                                'type' => 'showcase',
                                'id' => $this->showcase_id,
                                'mode' => 'link',
                                'file' => $this->mybb->get_input('json_file'),
                            ], false)
                        );
                    }

                    $showcase_data = [];

                    $collection_change_ignored = false;

                    foreach (TABLES_DATA['myshowcase_config'] as $field_name => $field_definition) {
                        if (empty($field_definition['category']) ||
                            $field_definition['category'] !== $this->mybb->get_input('type')) {
                            continue;
                        }

                        if (isset($this->showcase_input[$field_name])) {
                            $showcase_data[$field_name] = $this->showcase_input[$field_name];
                        }
                    }

                    // The password is stored as a hash (decision D306): an empty field keeps the stored one, the remove control
                    // clears it, and a typed value is hashed. The typed value is never stored as it is.
                    if ((int)$this->mybb->get_input('showcase_password_clear', MyBB::INPUT_INT) === 1) {
                        $showcase_data['password'] = '';
                    } elseif (isset($showcase_data['password']) && $showcase_data['password'] !== '') {
                        $showcase_data['password'] = password_hash(
                            (string)$showcase_data['password'],
                            PASSWORD_DEFAULT
                        );
                    } else {
                        unset($showcase_data['password']);
                    }

                    if (isset($showcase_data['collection_id']) &&
                        showcaseDataTableExists($this->showcase_id) &&
                        (!empty($showcase->context->showcase->collection_id))) {
                        $collection_change_ignored = (int)$showcase_data['collection_id'] !== (int)$showcase->context->showcase->collection_id;

                        unset($showcase_data['collection_id']);
                    }

                    if (isset($showcase_data['subscriptions_enable'])) {
                        $showcase_data['subscriptions_enable'] = empty($showcase_data['subscriptions_enable']) ? 0 : 1;
                    }

                    if (isset($showcase_data['subscriptions_message_length'])) {
                        $showcase_data['subscriptions_message_length'] = min(
                            255,
                            max(0, (int)$showcase_data['subscriptions_message_length'])
                        );
                    }

                    // The route identifier is the first segment of the showcase URL, which the router matches with [a-z0-9]+.
                    if (isset($showcase_data['route_identifier']) &&
                        !preg_match('/^[a-z0-9]+$/', (string)$showcase_data['route_identifier'])) {
                        $error_messages[] = $this->language->myshowcase_admin_error_invalid_route_identifier;
                    }

                    if (isset($showcase_data['name']) && (
                            !$showcase_data['name'] ||
                            in_array($showcase_data['name'], array_column($this->showcases_cache, 'name')) &&
                            (function (string $showcaseName): bool {
                                $duplicatedName = false;

                                foreach ($this->showcases_cache as $showcase_data) {
                                    if ($showcase_data['name'] === $showcaseName && $showcase_data['showcase_id'] !== $this->showcase_id) {
                                        $duplicatedName = true;
                                    }
                                }

                                return $duplicatedName;
                            })(
                                $showcase_data['name']
                            )
                        )) {
                        $error_messages[] = $this->language->myshowcase_admin_error_duplicated_name;
                    }

                    if (!empty($showcase_data['route_identifier']) && (
                            in_array(
                                $showcase_data['route_identifier'],
                                array_column($this->showcases_cache, 'route_identifier')
                            ) &&
                            (function (string $route_identifier): bool {
                                $duplicateScript = false;

                                foreach ($this->showcases_cache as $showcase_data) {
                                    if ($showcase_data['route_identifier'] === $route_identifier && $showcase_data['showcase_id'] !== $this->showcase_id) {
                                        $duplicateScript = true;
                                    }
                                }

                                return $duplicateScript;
                            })(
                                $showcase_data['route_identifier']
                            )
                        )) {
                        $error_messages[] = $this->language->myshowcase_admin_error_duplicated_script_file;
                    }

                    if ($is_create_page) {
                        $rawTemplatePrefix = (string)($this->showcase_input['custom_template_prefix'] ?? TemplateSelection::TEMPLATE_PREFIX_USE_PRESET);
                        $presetJson = (string)($this->showcase_input['install_preset_json'] ?? '');
                        $showcase_data['custom_template_prefix'] = TemplateSelection::resolveCreateTemplatePrefix(
                            $rawTemplatePrefix,
                            $presetJson
                        );
                    } elseif (isset($showcase_data['custom_template_prefix'])) {
                        $showcase_data['custom_template_prefix'] = ShowcaseService::normalizeTemplatePrefix(
                            $showcase_data['custom_template_prefix']
                        );
                    }

                    if (isset($showcase_data['custom_language_prefix'])) {
                        $showcase_data['custom_language_prefix'] = LanguageSelection::normalizeSubmittedBasename(
                            (string)$showcase_data['custom_language_prefix']
                        );
                    }

                    foreach (
                        (new ShowcaseService($this->cache_manager))->validate(
                            $showcase_data,
                            $this->showcase_id
                        ) as $error
                    ) {
                        $error_messages[] = $this->language->{$error['key']} ?? $error['message'];
                    }

                    hooksRun('admin_summary_add_edit_post_main_other');

                    if (!$error_messages) {
                        $this->showcase_id = (new ShowcaseService($this->cache_manager))->save(
                            $showcase_data,
                            $is_create_page ? 0 : $this->showcase_id
                        );

                        if ($is_create_page) {
                            log_admin_action(['showcase_id' => $this->showcase_id]);

                            flash_message($this->language->myshowcase_admin_success_new_showcase, 'success');
                        } else {
                            log_admin_action(
                                ['showcase_id' => $this->showcase_id, 'type' => $this->mybb->get_input('type')]
                            );

                            if ($collection_change_ignored) {
                                flash_message(
                                    $this->language->myshowcase_admin_warning_collection_change_ignored,
                                    'error'
                                );
                            } else {
                                flash_message($this->language->myshowcase_admin_success_showcase_updated, 'success');
                            }
                        }

                        admin_redirect(
                            $this->url->build(
                                [
                                    'action' => 'update',
                                    'type' => $this->mybb->get_input('type'),
                                    'showcase_id' => $this->showcase_id
                                ]
                            ) . '#tab_' . $this->mybb->get_input('type')
                        );
                    }
                    break;
                case 'moderators':

                    if ($this->mybb->get_input('update') === 'permissions') {
                        foreach ($this->showcase_input as $moderatorID => $permissions) {
                            $permissions = array_map('intval', $permissions);

                            // Unchecked boxes are not submitted, so a missing flag means 0.
                            $moderator_data = [
                                ModeratorPermissions::EntriesCanView => $permissions[ModeratorPermissions::EntriesCanView] ?? 0,
                                ModeratorPermissions::CanManageComments => $permissions[ModeratorPermissions::CanManageComments] ?? 0,
                            ];

                            $showcase->context->moderators_repository->updateModerator($moderator_data, $moderatorID);
                        }
                    } elseif ($this->mybb->get_input('create') === 'group') {
                        $this->group_id = $this->mybb->get_input('usergroup', MyBB::INPUT_INT);

                        $query = $this->database->simple_select(
                            'usergroups',
                            'gid',
                            "gid='{$this->group_id}'"
                        );

                        if (!$this->database->num_rows($query)) {
                            flash_message($this->language->myshowcase_admin_error_invalid_group, 'error');

                            admin_redirect(
                                $this->url->build(
                                    ['action' => 'update', 'type' => 'moderators', 'showcase_id' => $this->showcase_id]
                                ) . '#tab_moderators'
                            );
                        }

                        $moderator_data = [
                            'showcase_id' => $this->showcase_id,
                            'user_id' => $this->group_id,
                            'group_id' => MODERATOR_TYPE_GROUP,
                            // the add forms carry no flag controls: a new row has both of its rights on (decision P1)
                            ModeratorPermissions::EntriesCanView => 1,
                            ModeratorPermissions::CanManageComments => 1,
                        ];

                        $showcase->context->moderators_repository->insertModerator($moderator_data);
                    } elseif ($this->mybb->get_input('create') === 'user') {
                        $userData = get_user_by_username($this->mybb->get_input('username'));

                        if (empty($userData['uid'])) {
                            flash_message($this->language->myshowcase_admin_error_invalid_group, 'error');

                            admin_redirect(
                                $this->url->build(
                                    ['action' => 'update', 'type' => 'moderators', 'showcase_id' => $this->showcase_id]
                                ) . '#tab_moderators'
                            );
                        }

                        $moderator_data = [
                            'showcase_id' => $this->showcase_id,
                            'user_id' => (int)$userData['uid'],
                            'group_id' => MODERATOR_TYPE_USER,
                            // the add forms carry no flag controls: a new row has both of its rights on (decision P1)
                            ModeratorPermissions::EntriesCanView => 1,
                            ModeratorPermissions::CanManageComments => 1,
                        ];

                        $showcase->context->moderators_repository->insertModerator($moderator_data);
                    }

                    $this->cache_manager->update(CacheDataTypes::Moderators);

                    log_admin_action(
                        ['showcase_id' => $this->showcase_id, 'type' => $this->mybb->get_input('type')]
                    );

                    flash_message($this->language->myshowcase_admin_success_showcase_edit_moderators, 'success');

                    admin_redirect(
                        $this->url->build(
                            ['action' => 'update', 'type' => 'moderators', 'showcase_id' => $this->showcase_id]
                        ) . '#tab_moderators'
                    );

                    break;
            }
        }

        $this->page->add_breadcrumb_item(
            $this->language->myshowcase_admin_summary_edit,
            $this->url->build(['action' => $is_create_page ? 'create' : 'update', 'showcase_id' => $this->showcase_id])
        );

        $this->page->output_header($this->language->myshowcase_admin_summary_edit);

        if ($error_messages) {
            $this->page->output_inline_error($error_messages);
        }

        $categories = [];

        foreach (TABLES_DATA['myshowcase_config'] as $field_name => $field_definition) {
            if (!isset($field_definition['category'])) {
                continue;
            }

            $categories[$field_definition['category']] = $this->language->{'myshowcase_admin_summary_create_update_category_' . $field_definition['category']};
        }

        if (!$is_create_page) {
            $categories['permissions'] = $this->language->myshowcase_admin_summary_create_update_category_permissions;

            $categories['moderators'] = $this->language->myshowcase_admin_summary_create_update_category_moderators;
        }

        hooksRun('admin_summary_add_edit_start');

        if ($is_create_page) {
            $this->page->output_nav_tabs($this->tabs, 'myshowcase_admin_summary_new');

            echo '<p><a class="button" href="' . JsonUi::url(['action' => 'create', 'type' => 'showcase']) . '">'
                . htmlspecialchars(JsonUi::text('create_from_json')) . '</a></p>';
        } else {
            $this->page->output_nav_tabs($this->tabs, 'myshowcase_admin_summary_edit');
        }

        $this->page->output_tab_control($categories);

        $this->mybb->input = array_merge(
            isset($showcase->context->showcase) ? (array)$showcase->context->showcase : [],
            $this->mybb->input
        );

        $categories_objects = [];

        foreach (TABLES_DATA['myshowcase_config'] as $field_name => $field_definition) {
            if (!isset($field_definition['category'])) {
                continue;
            }

            if (isset($field_definition['section'])) {
                $categories_objects[$field_definition['category']]['grouped'][$field_definition['section']][$field_name] = $field_definition;
            } else {
                $categories_objects[$field_definition['category']]['single'][$field_name] = $field_definition;
            }
        }

        foreach ($categories as $category_key => $category_title) {
            if (in_array($category_key, ['permissions', 'moderators'])) {
                continue;
            }

            echo "<div id=\"tab_{$category_key}\">\n";

            $form = new Form(
                $this->url->build(
                    [
                        'action' => $is_create_page ? 'create' : 'update',
                        'type' => $category_key,
                        'showcase_id' => $this->showcase_id
                    ]
                ) . '#tab_{$category_key}',
                'post',
                $is_create_page ? 'create' : 'update'
            );

            $form_container = new FormContainer(
                $this->language->{'myshowcase_admin_summary_create_update_category_' . $category_key . '_description'}
            );

            $managedColumns = $is_create_page ? [] : JsonLock::default()->managedColumns(
                'showcase',
                (array)$showcase->context->showcase
            );

            foreach ($categories_objects[$category_key]['single'] as $field_name => $field_definition) {
                $settingHtml = buildPermissionsRow(
                    $this->mybb,
                    $form,
                    $this->language,
                    $field_name,
                    $field_definition,
                    $category_key,
                    'myshowcase_admin_summary_create_update',
                    showcase_config: $showcase->context->showcase ?? ['showcase_id' => 0]
                );

                $isManaged = in_array($field_name, $managedColumns, true);

                $form_container->output_row(
                    $this->language->{'myshowcase_admin_summary_create_update_' . $field_name} ?? 'myshowcase_admin_summary_create_update_' . $field_name,
                    ($this->language->{'myshowcase_admin_summary_create_update_' . $field_name . '_description'} ?? 'myshowcase_admin_summary_create_update_' . $field_name . '_description')
                    . ($isManaged ? JsonUi::managedNote() : ''),
                    $isManaged ? JsonUi::disable($settingHtml) : $settingHtml
                );
            }

            if ($category_key === 'general' && $is_create_page) {
                $presetOptions = [
                    '' => $this->language->myshowcase_admin_summary_install_preset_json_none,
                    'showcases/blog.json' => $this->language->myshowcase_admin_summary_install_preset_json_blog,
                    'showcases/downloads.json' => $this->language->myshowcase_admin_summary_install_preset_json_downloads,
                    'showcases/gallery.json' => $this->language->myshowcase_admin_summary_install_preset_json_gallery,
                ];

                $form_container->output_row(
                    $this->language->myshowcase_admin_summary_install_preset_json,
                    $this->language->myshowcase_admin_summary_install_preset_json_description,
                    $form->generate_select_box(
                        'showcase[install_preset_json]',
                        $presetOptions,
                        (string)($this->mybb->input['showcase']['install_preset_json'] ?? ''),
                        ['id' => 'install_preset_json']
                    )
                );
            }

            if ($category_key === 'general' && !$is_create_page) {
                $form_container->output_row(
                    JsonUi::text('json_file'),
                    JsonUi::text('json_file_description'),
                    JsonUi::fileSelect($form, 'json_file', 'showcase', (string)$showcase->context->showcase->json_file)
                );
            }

            foreach ($categories_objects[$category_key]['grouped'] ?? [] as $section => $section_settings) {
                $settingCode = '';

                foreach ($section_settings as $field_name => $field_definition) {
                    $settingHtml = buildPermissionsRow(
                        $this->mybb,
                        $form,
                        $this->language,
                        $field_name,
                        $field_definition,
                        $category_key,
                        'myshowcase_admin_summary_create_update',
                        true,
                    );

                    $settingCode .= in_array($field_name, $managedColumns, true)
                        ? JsonUi::disable($settingHtml) . JsonUi::managedNote()
                        : $settingHtml;
                }

                $form_container->output_row(
                    $this->language->{'myshowcase_admin_summary_create_update_' . $section},
                    '',
                    $settingCode
                );
            }

            $form_container->end();

            $form->output_submit_wrapper([
                $form->generate_submit_button($this->language->myshowcase_admin_button_submit),
                $form->generate_reset_button($this->language->myshowcase_admin_button_reset)
            ]);

            $form->end();

            echo "</div>\n";
        }

        if ($is_create_page) {
            hooksRun('admin_summary_add_edit_end');

            $this->page->output_footer();
        }

        //permissions tab
        echo "<div id=\"tab_permissions\">\n";

        $form = new Form(
            $this->url->build(
                ['action' => 'update', 'type' => 'permissions', 'showcase_id' => $this->showcase_id]
            ) . '#tab_permissions',
            'post',
            'update'
        );

        foreach (
            $showcase->context->permissions_repository->queryPermissions(
                query_fields: array_keys(TABLES_DATA['myshowcase_permissions'])
            ) as $existing
        ) {
            $existing_permissions[$existing['group_id']] = $existing;
        }

        $this->permissions_cache = $this->cache_manager->get(CacheDataTypes::Permissions);

        $field_list = [];

        foreach (PermissionsFactory::$permission_options_map as $permission_name => $permission_definition) {
            if (empty($permission_definition['is_group_permission']) || empty($permission_definition['dragging'])) {
                continue;
            }

            $field_list[$permission_name] = $this->language->{'myshowcase_admin_permissions_' . $permission_name . '_dragging'} ?? 'myshowcase_admin_permissions_' . $permission_name . '_dragging';
        }

        $form_container = new FormContainer(
            $this->language->myshowcase_admin_summary_permissions_form_permissions
        );

        $form_container->output_row_header(
            $this->language->myshowcase_admin_summary_permissions_form_group,
            ['class' => 'align_center', 'style' => 'width: 20%']
        );

        $form_container->output_row_header(
            $this->language->controls,
            ['class' => 'align_center', 'style' => 'width: 15%', 'colspan' => 2]
        );

        foreach ($this->groups_cache as $group_data) {
            $this->group_id = (int)$group_data['gid'];

            $has_custom_permissions = !empty($this->permissions_cache[$this->showcase_id][$this->group_id]);

            $group_title = format_name(htmlspecialchars_uni($group_data['title']), $group_data['gid']);

            if ($has_custom_permissions) {
                $inherited_text = $this->language->myshowcase_admin_summary_permissions_form_custom;
            } else {
                $inherited_text = $this->language->myshowcase_admin_summary_permissions_form_inherited;
            }

            $form_container->output_cell(
                "<strong>{$group_title}</strong> <small style=\"vertical-align: middle;\">({$inherited_text})</small>"
            );

            $permissions_url = $this->url->build(
                [
                    'action' => 'permissions',
                    'showcase_id' => $this->showcase_id,
                    'group_id' => $this->group_id
                ]
            );

            if ($has_custom_permissions) {
                $form_container->output_cell(
                    "<a href=\"{$permissions_url}\">{$this->language->myshowcase_admin_summary_permissions_form_edit}</a>",
                    ['class' => 'align_center']
                );

                $clear_permissions_url = $this->url->build(
                    [
                        'action' => 'clear_permission',
                        'showcase_id' => $this->showcase_id,
                        'group_id' => $this->group_id,
                        'my_post_key' => $this->mybb->post_code
                    ]
                );

                $form_container->output_cell(
                    "<a href=\"{$clear_permissions_url}\" onclick=\"return AdminCP.deleteConfirmation(this, '{$this->language->myshowcase_admin_summary_permissions_form_confirm_clear}')\">{$this->language->myshowcase_admin_summary_permissions_form_clear}</a>",
                    ['class' => 'align_center']
                );
            } else {
                $form_container->output_cell(
                    "<a href=\"{$permissions_url}\">{$this->language->myshowcase_admin_summary_permissions_form_set}</a>",
                    ['class' => 'align_center', 'colspan' => 2]
                );
            }

            $form_container->construct_row(['id' => 'row_' . $this->group_id]);
        }

        $form_container->end();

        $form->output_submit_wrapper(
            [$form->generate_submit_button($this->language->myshowcase_admin_summary_permissions_form_button_submit)]
        );

        $form->end();

        echo "</div>\n";

        echo "<div id=\"tab_moderators\">\n";

        $form = new Form(
            $this->url->build(['action' => 'update', 'type' => 'moderators', 'showcase_id' => $this->showcase_id]
            ) . '#tab_moderators',
            'post',
            'management'
        );

        $form_container = new FormContainer(
            $this->language->sprintf(
                $this->language->myshowcase_admin_summary_edit_moderator_permissions_assigned,
                $showcase->context->showcase->name
            )
        );

        echo $form->generate_hidden_field('update', 'permissions');

        $moderatorFlags = [
            ModeratorPermissions::EntriesCanView,
            ModeratorPermissions::CanManageComments,
        ];

        $form_container->output_row_header(
            $this->language->myshowcase_admin_summary_edit_moderator_permissions_name
        );

        foreach ($moderatorFlags as $moderatorFlag) {
            $form_container->output_row_header(
                $this->language->{'myshowcase_admin_permissions_' . $moderatorFlag},
                ['class' => 'align_center']
            );
        }

        $form_container->output_row_header(
            $this->language->myshowcase_admin_summary_edit_moderator_permissions_controls,
            ['width' => '30%', 'class' => 'align_center', 'colspan' => 2]
        );

        foreach (
            $showcase->context->moderators_repository->queryModerators(
                query_fields: [
                    'moderator_id',
                    'user_id',
                    'group_id',
                    'group_id',
                    'showcase_id',
                    ...$moderatorFlags,
                ],
                query_options: ['order_by' => 'group_id']
            ) as $moderator_data
        ) {
            if (!empty($moderator_data['group_id'])) {
                $moderator_data['img'] = "<img src=\"styles/{$this->page->style}/images/icons/group.png\" alt=\"{$this->language->myshowcase_moderators_group}\" title=\"{$this->language->myshowcase_moderators_group}\" />";

                foreach ($this->groups_cache as $group_data) {
                    if ($group_data['gid'] === $moderator_data['user_id']) {
                        $moderator_data['title'] = $group_data['title'];
                    }
                }

                $form_container->output_cell(
                    "{$moderator_data['img']} <a href=\"index.php?module=user-groups&amp;action=update&amp;group_id={$moderator_data['group_id']}\">" . htmlspecialchars_uni(
                        $moderator_data['title']
                    ) . '</a>'
                );
            } else {
                $moderator_data['img'] = "<img src=\"styles/{$this->page->style}/images/icons/user.png\" alt=\"{$this->language->myshowcase_moderators_user}\" title=\"{$this->language->myshowcase_moderators_user}\" />";

                $userData = get_user($moderator_data['user_id']);

                $form_container->output_cell(
                    "{$moderator_data['img']} <a href=\"index.php?module=user-users&amp;action=update&amp;user_id={$moderator_data['showcase_id']}\">" . htmlspecialchars_uni(
                        $userData['username']
                    ) . '</a>'
                );
            }

            foreach ($moderatorFlags as $moderatorFlag) {
                $form_container->output_cell(
                    $form->generate_check_box(
                        "showcase[{$moderator_data['moderator_id']}][{$moderatorFlag}]",
                        1,
                        '',
                        ['checked' => !empty($moderator_data[$moderatorFlag])]
                    ),
                    ['class' => 'align_center']
                );
            }

            $edit_moderator_url = $this->url->build([
                'action' => 'update',
                'type' => 'moderator',
                'showcase_id' => $this->showcase_id,
                'moderator_id' => $moderator_data['moderator_id'],
                'my_post_key' => $this->mybb->post_code
            ]);

            $form_container->output_cell(
                "<a href=\"{$edit_moderator_url}\">{$this->language->myshowcase_admin_button_edit}</a>",
                ['class' => 'align_center']
            );

            $delete_moderator_url = $this->url->build([
                    'action' => 'update',
                    'type' => 'delete',
                    'showcase_id' => $this->showcase_id,
                    'moderator_id' => $moderator_data['moderator_id'],
                    'my_post_key' => $this->mybb->post_code
                ]) . '#tab_moderators';

            $form_container->output_cell(
                "<a href=\"{$delete_moderator_url}\" onclick=\"return AdminCP.deleteConfirmation(this, '{$this->language->myshowcase_admin_confirm_moderator_delete}')\">{$this->language->myshowcase_admin_button_delete}</a>",
                ['class' => 'align_center']
            );

            $form_container->construct_row();
        }

        if (!$form_container->num_rows()) {
            $form_container->output_cell(
                $this->language->myshowcase_admin_summary_edit_moderator_permissions_empty,
                ['colspan' => 8, 'class' => 'align_center']
            );

            $form_container->construct_row();
        }

        $form_container->end();

        $form->output_submit_wrapper(
            [
                $form->generate_submit_button(
                    $this->language->myshowcase_admin_button_submit_save_moderator_permissions
                )
            ]
        );

        $form->end();

        echo '<br />';

        // Add Usergropups
        $form = new Form(
            $this->url->build(['action' => 'update', 'type' => 'moderators', 'showcase_id' => $this->showcase_id]
            ) . '#tab_moderators',
            'post',
            'management'
        );

        echo $form->generate_hidden_field('create', 'group');

        $form_container = new FormContainer(
            $this->language->myshowcase_admin_summary_edit_moderator_permissions_add_group
        );

        $form_container->output_row(
            $this->language->myshowcase_admin_summary_edit_moderator_permissions_add_group_group . ' <em>*</em>',
            $this->language->myshowcase_admin_summary_edit_moderator_permissions_add_group_group_description,
            $form->generate_select_box(
                'usergroup',
                (function (): array {
                    $groupObjects = [];

                    foreach ($this->groups_cache as $groupData) {
                        $this->group_id = (int)$groupData['gid'];

                        $group_title = htmlspecialchars_uni($groupData['title']);

                        $groupObjects[$this->group_id] = $this->language->myshowcase_admin_user_group . ' ' . $this->group_id . ': ' . $group_title;
                    }

                    return $groupObjects;
                })(),
                $this->mybb->get_input('usergroup'),
                ['id' => 'usergroup']
            ),
            'usergroup'
        );

        $form_container->end();

        $form->output_submit_wrapper(
            [$form->generate_submit_button($this->language->myshowcase_admin_button_submit_add_moderator_group)]
        );

        $form->end();

        echo '<br />';

        //create Users
        $form = new Form(
            $this->url->build(['action' => 'update', 'type' => 'moderators', 'showcase_id' => $this->showcase_id]
            ) . '#tab_moderators',
            'post',
            'management'
        );

        echo $form->generate_hidden_field('create', 'user');

        $form_container = new FormContainer(
            $this->language->myshowcase_admin_summary_edit_moderator_permissions_add_user
        );

        $form_container->output_row(
            $this->language->myshowcase_admin_summary_edit_moderator_permissions_add_user_username . ' <em>*</em>',
            $this->language->myshowcase_admin_summary_edit_moderator_permissions_add_user_username_description,
            $form->generate_text_box(
                'showcase[username]',
                '',
                ['id' => 'username']
            ),
            'username'
        );

        $form_container->end();

        // Autocompletion for usernames
        echo '
		<link rel="stylesheet" href="../jscripts/select2/select2.css">
		<script type="text/javascript" src="../jscripts/select2/select2.min.js?ver=1804"></script>
		<script type="text/javascript">
		<!--
		$("#username").select2({
			placeholder: "' . $this->language->search_for_a_user . '",
			minimumInputLength: 2,
			multiple: false,
			ajax: { // instead of writing the function to execute the request we use Select2\'s convenient helper
				url: "../xmlhttp.php?action=get_users",
				dataType: \'json\',
				data: function (term, page) {
					return {
						query: term, // search_field term
					};
				},
				results: function (data, page) { // parse the results into the format expected by Select2.
					// since we are using custom formatting functions we do not need to alter remote JSON data
					return {results: data};
				}
			},
			initSelection: function(element, callback) {
				var query = $(element).val();
				if (query !== "") {
					$.ajax("../xmlhttp.php?action=get_users&getone=1", {
						data: {
							query: query
						},
						dataType: "json"
					}).done(function(data) { callback(data); });
				}
			},
		});

		$(\'[for=username]\').on(\'click\', function(){
			$("#username").select2(\'open\');
			return false;
		});
		// -->
		</script>';

        $form->output_submit_wrapper(
            [$form->generate_submit_button($this->language->myshowcase_admin_button_submit_add_moderator_user)]
        );

        $form->end();

        echo "</div>\n";

        hooksRun('admin_summary_add_edit_end');

        $this->page->output_footer();
    }

    private function showcaseTableCreateRebuild(): void
    {
        $showcase = (new BuildShowcase())->getShowcase($this->showcase_id);

        if (empty($showcase)) {
            flash_message($this->language->myshowcase_admin_error_invalid_showcase, 'error');

            admin_redirect($this->url->build());
        }

        $data_table_structure = dataTableStructureGet($this->showcase_id);

        hooksRun('admin_summary_table_create_rebuild_start');

        // $showcase->data_table_exists was read before the table was created: ask the database again.
        $table_existed = $showcase->data_table_exists;

        $conversionErrors = count(SchemaManager::columnErrors());

        dbVerifyTables(["myshowcase_data{$this->showcase_id}" => $data_table_structure]);

        // SchemaManager flashed one error for every column whose type could not be changed (the data does not fit
        // the new type); do not report the rebuild as a success on top of that.
        if (count(SchemaManager::columnErrors()) > $conversionErrors) {
            admin_redirect($this->url->build());
        }

        if (showcaseDataTableExists($this->showcase_id)) {
            log_admin_action([
                'showcase_id' => $this->showcase_id,
                'data_table_exists' => $table_existed
            ]);

            if ($table_existed) {
                flash_message($this->language->myshowcase_admin_success_table_rebuilt, 'success');
            } else {
                flash_message($this->language->myshowcase_admin_success_table_created, 'success');
            }
        } else {
            flash_message($this->language->myshowcase_admin_error_table_create, 'error');
        }

        admin_redirect($this->url->build());
    }

    private function showcaseTableDrop(): void
    {
        $showcase_data = showcaseGet(["showcase_id='{$this->showcase_id}'"], ['name'], ['limit' => 1]);

        if (!$showcase_data) {
            flash_message($this->language->myshowcase_admin_error_invalid_showcase, 'error');

            admin_redirect($this->url->build());
        }

        hooksRun('admin_summary_table_drop_start');

        $showcaseName = $showcase_data['name'];

        $showcase = (new BuildShowcase())->getShowcase($this->showcase_id);

        if ($showcase->context->entries_repository->queryEntries()) {
            flash_message($this->language->myshowcase_admin_error_table_drop, 'error');

            admin_redirect($this->url->build());
        }

        if ($this->mybb->request_method === 'post') {
            if (!verify_post_check($this->mybb->get_input('my_post_key'), true)) {
                flash_message($this->language->myshowcase_admin_error_invalid_post_key, 'error');

                admin_redirect($this->url->build());
            }

            if (isset($this->mybb->input['no'])) {
                admin_redirect($this->url->build());
            }

            hooksRun('admin_summary_table_drop_post');

            if (showcaseDataTableExists($this->showcase_id)) {
                showcaseDataTableDrop($this->showcase_id);

                $showcase->context->showcases_repository->updateShowcase(['is_enabled' => 0]);
            }

            flash_message($this->language->myshowcase_admin_success_table_dropped, 'success');

            admin_redirect($this->url->build());
        }

        $this->page->output_confirm_action(
            $this->url->build(['action' => 'drop_table', 'showcase_id' => $this->showcase_id]),
            $this->language->sprintf($this->language->myshowcase_admin_confirm_table_drop, $showcaseName)
        );
    }

    private function showcaseDelete(): void
    {
        $showcase_data = showcaseGet(["showcase_id='{$this->showcase_id}'"], [], ['limit' => 1]);

        if (!$showcase_data) {
            flash_message($this->language->myshowcase_admin_error_invalid_showcase, 'error');

            admin_redirect($this->url->build());
        }

        hooksRun('admin_summary_delete_start');

        $showcaseName = $showcase_data['name'];

        if ($this->mybb->request_method === 'post') {
            if (!verify_post_check($this->mybb->get_input('my_post_key'), true)) {
                flash_message($this->language->myshowcase_admin_error_invalid_post_key, 'error');

                admin_redirect($this->url->build());
            }

            if (isset($this->mybb->input['no'])) {
                admin_redirect($this->url->build());
            }

            hooksRun('admin_summary_delete_post');

            showcaseDelete($this->showcase_id);

            $this->cache_manager->update(CacheDataTypes::Config);

            $this->cache_manager->update(CacheDataTypes::Permissions);

            log_admin_action(['showcase_id' => $this->showcase_id]);

            if (showcaseGet(["showcase_id='{$this->showcase_id}'"], [], ['limit' => 1])) {
                flash_message($this->language->myshowcase_admin_error_showcase_delete, 'error');
            } else {
                flash_message($this->language->myshowcase_admin_success_showcase_deleted, 'success');
            }

            admin_redirect($this->url->build());
        }

        $this->page->output_confirm_action(
            $this->url->build(['action' => 'delete', 'showcase_id' => $this->showcase_id]),
            $this->language->sprintf(
                $this->language->myshowcase_admin_confirm_showcase_delete,
                $showcaseName
            )
        );
    }

    private function showcaseMain(): void
    {
        hooksRun('admin_summary_main_start');

        $this->page->output_header($this->language->myshowcase_admin_summary);

        $this->page->output_nav_tabs($this->tabs, 'myshowcase_admin_summary');

        $form_container = new FormContainer($this->language->myshowcase_summary_existing);

        $form_container->output_row_header(
            $this->language->myshowcase_summary_id,
            ['width' => '2%', 'class' => 'align_center']
        );

        $form_container->output_row_header(
            $this->language->myshowcase_summary_name,
            ['width' => '10%', 'class' => 'align_center']
        );

        $form_container->output_row_header(
            $this->language->myshowcase_summary_entries_count,
            ['width' => '5%', 'class' => 'align_center']
        );

        $form_container->output_row_header(
            $this->language->myshowcase_summary_comment_count,
            ['width' => '5%', 'class' => 'align_center']
        );

        $form_container->output_row_header(
            $this->language->myshowcase_summary_attachments_count,
            ['width' => '5%', 'class' => 'align_center']
        );

        $form_container->output_row_header(
            $this->language->myshowcase_summary_attachments_size,
            ['width' => '5%', 'class' => 'align_center']
        );

        $form_container->output_row_header(
            $this->language->myshowcase_summary_field_set,
            ['width' => '5%', 'class' => 'align_center']
        );

        $form_container->output_row_header(
            $this->language->myshowcase_summary_status,
            ['width' => '2%', 'class' => 'align_center']
        );

        $form_container->output_row_header(
            $this->language->controls,
            ['width' => '5%', 'class' => 'align_center']
        );

        $showcaseObjects = showcaseGet([],
            array_keys(TABLES_DATA['myshowcase_config']),
            ['order_by' => 'display_order']);

        if (!$showcaseObjects) {
            $form_container->output_cell($this->language->myshowcase_summary_no_myshowcases, ['colspan' => 9]);

            $form_container->construct_row();
        } else {
            foreach ($showcaseObjects as $showcase_id => $showcase_data) {
                $showcase = (new BuildShowcase())->getShowcase($showcase_id);

                $showcaseTotalEntries = $showcaseTotalAttachments = $showcaseTotalFilesSize = $showcaseTotalComments = 0;

                $entries_repository = new EntriesRepository(
                    $this->database,
                    $this->mybb,
                    $showcase->context->showcase
                );

                $comments_repository = new CommentsRepository($this->database, $showcase->context->showcase);

                $attachments_repository = new AttachmentsRepository($this->database, $showcase->context->showcase);

                $collection_id = (int)$showcase_data['collection_id'];

                if ($showcase->data_table_exists) {
                    $showcaseTotalEntries = $entries_repository->queryEntryCount();

                    $showcaseTotalAttachments = $attachments_repository->queryAttachmentCount();

                    $showcaseTotalFilesSize = $attachments_repository->queryAttachmentSum();

                    $showcaseTotalComments = $comments_repository->queryCommentCount();
                }

                $url_edit = $this->url->build(['action' => 'update', 'showcase_id' => $showcase_id]);

                // Build popup menu
                $popup = new PopupMenu("myshowcase_{$showcase_id}", $this->language->options);

                $popup->add_item(
                    $this->language->myshowcase_summary_edit,
                    $url_edit,
                );

                //grab status images at same time
                if (!empty($showcase_data['is_enabled'])) {
                    $statusImage = "styles/{$this->page->style}/images/icons/bullet_on.png";

                    $statusText = $this->language->myshowcase_summary_status_enabled;
                } else {
                    $statusImage = "styles/{$this->page->style}/images/icons/bullet_off.png";

                    $statusText = $this->language->myshowcase_summary_status_disabled;
                }

                //override status if table does not exist
                if (!$showcase->data_table_exists) {
                    $statusImage = "styles/{$this->page->style}/images/icons/error.png";

                    $statusText = $this->language->myshowcase_summary_status_notable;

                    $popup->add_item(
                        $this->language->myshowcase_summary_createtable,
                        $this->url->build(['action' => 'create_table', 'showcase_id' => $showcase_id])
                    );
                } else //create delete table popup item
                {
                    $popup->add_item(
                        $this->language->myshowcase_summary_rebuildtable,
                        $this->url->build(['action' => 'rebuild_table', 'showcase_id' => $showcase_id])
                    );

                    $popup->add_item(
                        $this->language->myshowcase_summary_deletetable,
                        $this->url->build(['action' => 'drop_table', 'showcase_id' => $showcase_id])
                    );
                }

                $popup->add_item(
                    $this->language->myshowcase_summary_seo,
                    $this->url->build(['action' => 'viewRewrites', 'showcase_id' => $showcase_data['showcase_id']])
                );

                $popup->add_item(
                    $this->language->myshowcase_summary_delete,
                    $this->url->build(['action' => 'delete', 'showcase_id' => $showcase_id])
                );

                $popup->add_item(
                    JsonUi::text('export'),
                    JsonUi::url(['action' => 'export', 'type' => 'showcase', 'id' => $showcase_id])
                );

                $showcase_data['attachments_uploads_path'] = $showcase_data['attachments_uploads_path'] ?? $this->language->myshowcase_summary_not_specified;

                $form_container->output_cell($showcase_id, ['class' => 'align_center']);

                $jsonInfo = ($showcase_data['json_file'] ?? '') !== ''
                    ? JsonUi::rowInfo(
                        'showcase',
                        (int)$showcase_id,
                        $showcase_data,
                        (new JsonSync($this->cache_manager))->statusOf($showcase_data, 'showcase')
                    )
                    : '';

                $form_container->output_cell("<a href='{$url_edit}'>{$showcase_data['name']}</a>" . $jsonInfo);

                $form_container->output_cell($showcaseTotalEntries, ['class' => 'align_center']);

                $form_container->output_cell($showcaseTotalComments, ['class' => 'align_center']);

                $form_container->output_cell($showcaseTotalAttachments, ['class' => 'align_center']);

                $form_container->output_cell(
                    get_friendly_size($showcaseTotalFilesSize),
                    ['class' => 'align_center']
                );

                $collection_data = collectionGet(
                    ["collection_id='{$collection_id}'"],
                    ['name'],
                    ['limit' => 1]
                );

                $form_container->output_cell(
                    ($collection_data['name'] ?? '') . ' (ID=' . $collection_id . ')',
                    ['class' => 'align_center']
                );

                $form_container->output_cell(
                    '<img src="' . $statusImage . '" title="' . $statusText . '">',
                    ['class' => 'align_center']
                );

                $form_container->output_cell($popup->fetch(), ['class' => 'align_center']);

                $form_container->construct_row();
            }
        }

        $form_container->end();

        hooksRun('admin_summary_main_end');

        $this->page->output_footer();
    }
}