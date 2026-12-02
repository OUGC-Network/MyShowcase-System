<?php

declare(strict_types=1);

namespace MyShowcase\Service;

use DB_MySQLi;
use DB_PgSQL;
use DB_SQLite;
use MyShowcase\Collection\Collection;
use MyShowcase\Entity\PermissionEntity;
use MyShowcase\Entity\ShowcaseEntity;
use MyShowcase\Entity\UserEntity;
use MyShowcase\Enum\FormTypes;
use MyShowcase\Repository\PermissionsRepository;
use MyShowcase\Security\PermissionsFactory;
use MysqlPdoDbDriver;
use PostgresPdoDbDriver;

use const MyShowcase\Plugin\Core\TABLES_DATA;

class UsersManager
{
    private Collection $users;

    private ?PermissionsRepository $globalPermissionsRepository = null;

    public function __construct(
        private readonly DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database,
        private readonly ShowcaseEntity $showcase,
        private readonly PermissionsRepository $permissions_repository,
    ) {
        $this->users = new Collection();
    }

    /**
     * @return Collection<UserEntity>
     */
    public function getUsers(): Collection
    {
        return $this->users;
    }

    public function getUserByID(int $user_id): UserEntity|bool
    {
        if (!$this->users->offsetExists($user_id)) {
            return false;
        }

        return $this->users->offsetGet($user_id);
    }

    public function addUser(array $user_data): void
    {
        if (!$this->users->contains($user_data)) {
            $this->users[(int)$user_data['uid']] = new UserEntity();

            foreach ($user_data as $key => $value) {
                $this->users[(int)$user_data['uid']]->$key = $value;
            }

            $this->userPermissionsGet($this->users[(int)$user_data['uid']]);
        }
    }

    /**
     * get user permissions for a specific showcase
     *
     * @param UserEntity $user The user to build permissions for
     * @return void user permissions for the specific showcase
     */
    public function userPermissionsGet(UserEntity $user): void
    {
        $permissions_cache = [];

        // we apply the more restrictive permissions by default
        foreach (PermissionsFactory::$permission_options_map as $permission_name => $permission_definition) {
            switch ($permission_definition['input_type']) {
                case FormTypes::PermissionBoolean:
                    $permissions_cache[$user->uid][$permission_name] = PermissionEntity::BOOLEAN_TYPE_DISALLOW;

                    break;
                case FormTypes::Number:
                    if (!empty($permission_definition['zero_unlimited'])) {
                        // 0 is the one meaning of unlimited, so it is also the starting point.
                        $permissions_cache[$user->uid][$permission_name] = PermissionEntity::NUMERIC_TYPE_UNLIMITED;
                    } elseif (empty($permission_definition['highest'])) {
                        $permissions_cache[$user->uid][$permission_name] = PermissionEntity::NUMERIC_TYPE_INFINITY;
                    } else {
                        $permissions_cache[$user->uid][$permission_name] = PermissionEntity::NUMERIC_TYPE_LOWER;
                    }

                    break;
                case FormTypes::SelectTimeInterval:
                    $permissions_cache[$user->uid][$permission_name] = PermissionEntity::TIME_INTERVAL_TYPE_DAYS;

                    break;
            }
        }

        // if disabled, we keep restrictive defaults
        if (empty($this->showcase->is_enabled)) {
            $user->setPermissions($permissions_cache[$user->uid]);

            return;
        }

        $user_data = get_user($user->uid);

        // we follow with global group permissions
        if (empty($user_data['uid'])) {
            $user_groups_ids = [PermissionEntity::GROUP_GUESTS];
        } else {
            $user_groups_ids = array_filter(
                array_unique(
                    array_map(
                        'intval',
                        explode(',', "{$user_data['usergroup']},{$user_data['additionalgroups']}")
                    )
                )
            );
        }

        $user_groups_ids = implode("','", $user_groups_ids);

        $group_permissions_cache = [];

        $unlimited_permissions = [];

        if ($this->globalPermissionsRepository === null) {
            $this->globalPermissionsRepository = new PermissionsRepository($this->database);
        }

        foreach (
            $this->globalPermissionsRepository->queryPermissions(
                ["group_id IN ('{$user_groups_ids}')"],
                array_keys(TABLES_DATA['myshowcase_permissions'])
            ) as $permission_id => $permission_data
        ) {
            $group_permissions_cache[$permission_data['group_id']] = $permission_data;
        }

        // Decision D217: a group with no global row has the defaults of the ACP form, read here and never written (a group that
        // was created after the installation). Per-showcase rows, read next, still replace a group's values as before.
        foreach (explode("','", $user_groups_ids) as $group_id_text) {
            $group_id = (int)$group_id_text;

            if (!isset($group_permissions_cache[$group_id])) {
                $group_permissions_cache[$group_id] = ['group_id' => $group_id]
                    + array_merge(
                        PermissionsRepository::defaultValues(),
                        PermissionsRepository::globalGroupOverrides($group_id)
                    );
            }
        }

        foreach (
            $this->permissions_repository->queryPermissions(
                ["group_id IN ('{$user_groups_ids}')"],
                array_keys(TABLES_DATA['myshowcase_permissions'])
            ) as $permission_id => $permission_data
        ) {
            $group_permissions_cache[$permission_data['group_id']] = $permission_data;
        }

        foreach ($group_permissions_cache as $group_id => $permission_data) {
            foreach (PermissionsFactory::$permission_options_map as $permission_name => $permission_definition) {
                if (empty($permission_definition['is_group_permission'])) {
                    continue;
                }

                switch ($permission_definition['input_type']) {
                    case FormTypes::PermissionBoolean:
                        if ($permissions_cache[$user->uid][$permission_name] === PermissionEntity::BOOLEAN_TYPE_NEVER) {
                            break;
                        }

                        switch ($permission_data[$permission_name]) {
                            case PermissionEntity::BOOLEAN_TYPE_NEVER:
                                $permissions_cache[$user->uid][$permission_name] = PermissionEntity::BOOLEAN_TYPE_NEVER;

                                break;
                            case PermissionEntity::BOOLEAN_TYPE_ALLOW:
                                $permissions_cache[$user->uid][$permission_name] = PermissionEntity::BOOLEAN_TYPE_ALLOW;

                                break;
                            case PermissionEntity::BOOLEAN_TYPE_DISALLOW:
                                // Boolean flags stay integers: PermissionEntity types several of them as int.
                                $permissions_cache[$user->uid][$permission_name] = (int)max(
                                    (float)$permissions_cache[$user->uid][$permission_name],
                                    PermissionEntity::BOOLEAN_TYPE_DISALLOW
                                );

                                break;
                        }

                        break;
                    case FormTypes::Number:
                    case FormTypes::SelectTimeInterval:
                        // Database drivers may return numbers as strings: compare integers.
                        $permission_value = (int)$permission_data[$permission_name];

                        // Like MyBB core for its "0 is unlimited" group permissions: a group that gives 0 makes the
                        // permission unlimited, and no other group's value takes that back.
                        if (!empty($permission_definition['zero_unlimited']) &&
                            $permission_value === PermissionEntity::NUMERIC_TYPE_UNLIMITED) {
                            $unlimited_permissions[$permission_name] = true;

                            break;
                        }

                        if (empty($permission_definition['highest'])) {
                            $permissions_cache[$user->uid][$permission_name] = min(
                                (float)$permissions_cache[$user->uid][$permission_name],
                                (float)$permission_value
                            );
                        } else {
                            $permissions_cache[$user->uid][$permission_name] = max(
                                (float)$permissions_cache[$user->uid][$permission_name],
                                (float)$permission_value
                            );
                        }
                }
            }
        }

        foreach (array_keys($unlimited_permissions) as $permission_name) {
            $permissions_cache[$user->uid][$permission_name] = PermissionEntity::NUMERIC_TYPE_UNLIMITED;
        }

        // todo, get user specific permissions

        // todo, get moderator permissions

        $user->setPermissions($permissions_cache[$user->uid]);
    }
}