<?php

declare(strict_types=1);

/**
 * Installed-metadata folder schema audit for fresh_install.py (Stage G1).
 * Included from fresh_fixture.php command folder-schema-audit.
 */

use const MyShowcase\SETTINGS;

$prohibited = ['parent_folder_id', 'folder_slug', 'folders_max_depth', 'entry_count', 'cover_entry_id', 'cover_attachment_id'];
$requiredFolders = [
    'folder_id', 'public_id', 'showcase_id', 'user_id', 'name', 'description', 'visibility',
    'password', 'display_order', 'dateline', 'update_dateline',
];
$requiredEntries = ['folder_entry_id', 'folder_id', 'entry_id', 'display_order', 'dateline'];
$requiredConfig = [
    'folders_enabled', 'folders_label_singular', 'folders_label_plural',
    'folders_multiple_membership', 'folders_max_per_user',
];
$requiredPermissions = ['folders_can_create', 'folders_can_add_others_entries', 'folders_can_set_password'];
$slugLength = (int)(SETTINGS['slugLength'] ?? 10);

$normalizeField = static function (array $field): array {
  $name = (string)($field['Field'] ?? $field['name'] ?? '');
  $type = (string)($field['Type'] ?? $field['type'] ?? '');
  $nullRaw = $field['Null'] ?? $field['_nullable'] ?? null;
  $notnull = strtoupper((string)$nullRaw) === 'NO' || (int)($field['notnull'] ?? 0) === 1;
  $default = $field['Default'] ?? $field['dflt_value'] ?? $field['default'] ?? null;
  $pk = strtolower((string)($field['Key'] ?? $field['_key'] ?? '')) === 'pri' || (int)($field['pk'] ?? 0) === 1;

  return [
    'name' => $name,
    'type' => $type,
    'notnull' => $notnull,
    'default' => $default,
    'pk' => $pk,
  ];
};

$collectIndexes = static function (string $table) use ($db): array {
  $full = $db->table_prefix . $table;
  $indexes = [];
  $engine = (string)$db->type;

  if (str_contains($engine, 'sqlite')) {
    $list = $db->write_query("PRAGMA index_list('{$full}')");
    while ($idx = $db->fetch_array($list)) {
      $name = (string)($idx['name'] ?? '');
      $cols = [];
      $info = $db->write_query("PRAGMA index_info('{$name}')");
      while ($part = $db->fetch_array($info)) {
        $cols[] = (string)($part['name'] ?? '');
      }
      $indexes[] = [
        'name' => $name,
        'unique' => (int)($idx['unique'] ?? 0) === 1,
        'columns' => $cols,
      ];
    }
    return $indexes;
  }

  if (str_contains($engine, 'mysqli') || str_contains($engine, 'mysql')) {
    $list = $db->write_query("SHOW INDEX FROM {$full}");
    $byName = [];
    while ($row = $db->fetch_array($list)) {
      $name = (string)($row['Key_name'] ?? '');
      if ($name === '') {
        continue;
      }
      if (!isset($byName[$name])) {
        $byName[$name] = [
          'name' => $name,
          'unique' => (string)($row['Non_unique'] ?? '1') === '0',
          'columns' => [],
        ];
      }
      $byName[$name]['columns'][(int)($row['Seq_in_index'] ?? 0)] = (string)($row['Column_name'] ?? '');
    }
    foreach ($byName as &$def) {
      ksort($def['columns']);
      $def['columns'] = array_values($def['columns']);
    }
    unset($def);
    return array_values($byName);
  }

  $escaped = $db->escape_string($full);
  $list = $db->write_query("SELECT indexname, indexdef FROM pg_indexes WHERE tablename='{$escaped}'");
  while ($row = $db->fetch_array($list)) {
    $def = (string)($row['indexdef'] ?? '');
    preg_match('/\\(([^)]+)\\)/', $def, $m);
    $cols = $m[1] ?? '';
    $cols = array_values(array_filter(array_map(static fn(string $c): string => trim($c, " \""), explode(',', $cols))));
    $indexes[] = [
      'name' => (string)($row['indexname'] ?? ''),
      'unique' => str_contains(strtoupper($def), 'UNIQUE'),
      'columns' => $cols,
    ];
  }

  return $indexes;
};

$indexHasColumns = static function (array $indexes, array $columns, bool $unique) use (&$indexHasColumns): bool {
  foreach ($indexes as $index) {
    if ($unique && empty($index['unique'])) {
      continue;
    }
    if (!$unique && !empty($index['unique'])) {
      continue;
    }
    $have = $index['columns'] ?? [];
    if ($have === $columns) {
      return true;
    }
  }

  return false;
};

$issues = [];
$metadataNotes = [];
$tables = [];
$prohibitedFound = [];

foreach (['myshowcase_folders' => $requiredFolders, 'myshowcase_folder_entries' => $requiredEntries] as $table => $required) {
  $columns = [];
  foreach ($db->show_fields_from($table) as $field) {
    if (!is_array($field)) {
      continue;
    }
    $norm = $normalizeField($field);
    if ($norm['name'] !== '') {
      $columns[$norm['name']] = $norm;
    }
  }
  $missing = array_values(array_diff($required, array_keys($columns)));
  foreach ($prohibited as $column) {
    if (isset($columns[$column])) {
      $prohibitedFound[] = "{$table}.{$column}";
    }
  }

  $indexes = $collectIndexes($table);
  $tables[$table] = ['columns' => $columns, 'missing' => $missing, 'indexes' => $indexes];

  if ($table === 'myshowcase_folders') {
    $nameCol = $columns['name'] ?? null;
    if ($nameCol === null) {
      $issues[] = 'myshowcase_folders.name missing';
    } elseif (!$nameCol['notnull']) {
      $issues[] = 'myshowcase_folders.name must be NOT NULL';
    }
    if ($nameCol !== null && $nameCol['default'] !== null) {
      $defaultString = trim((string)$nameCol['default'], "'\"");
      if ($defaultString === '') {
        $metadataNotes[] = 'myshowcase_folders.name carries portable empty-string default; approved logical schema has no default (gate D45).';
      } else {
        $issues[] = 'myshowcase_folders.name unexpected default: ' . json_encode($nameCol['default']);
      }
    }
    $public = $columns['public_id'] ?? null;
    if ($public && !$public['notnull']) {
      $issues[] = 'myshowcase_folders.public_id must be NOT NULL';
    }
    $folderPk = $columns['folder_id']['pk'] ?? false;
    if (!$folderPk) {
      $issues[] = 'myshowcase_folders.folder_id is not primary key';
    }
    if (!$indexHasColumns($indexes, ['public_id'], true)) {
      $issues[] = 'myshowcase_folders missing UNIQUE(public_id)';
    }
    if (!$indexHasColumns($indexes, ['showcase_id', 'user_id', 'display_order'], false)) {
      $issues[] = 'myshowcase_folders missing INDEX(showcase_id,user_id,display_order)';
    }
    if (!$indexHasColumns($indexes, ['user_id'], false)) {
      $issues[] = 'myshowcase_folders missing INDEX(user_id)';
    }
  }

  if ($table === 'myshowcase_folder_entries') {
    $entryPk = $columns['folder_entry_id']['pk'] ?? false;
    if (!$entryPk) {
      $issues[] = 'myshowcase_folder_entries.folder_entry_id is not primary key';
    }
    if (!$indexHasColumns($indexes, ['folder_id', 'entry_id'], true)) {
      $issues[] = 'myshowcase_folder_entries missing UNIQUE(folder_id,entry_id)';
    }
    if (!$indexHasColumns($indexes, ['entry_id'], false)) {
      $issues[] = 'myshowcase_folder_entries missing INDEX(entry_id)';
    }
  }
}

$permissionColumns = [];
foreach ($db->show_fields_from('myshowcase_permissions') as $field) {
  if (!is_array($field)) {
    continue;
  }
  $norm = $normalizeField($field);
  if ($norm['name'] !== '') {
    $permissionColumns[$norm['name']] = $norm;
  }
}
$missingPermissionColumns = [];
foreach ($requiredPermissions as $column) {
  if (!isset($permissionColumns[$column])) {
    $missingPermissionColumns[] = $column;
  }
}

$moderatorColumns = [];
foreach ($db->show_fields_from('myshowcase_moderators') as $field) {
  if (!is_array($field)) {
    continue;
  }
  $norm = $normalizeField($field);
  if ($norm['name'] !== '') {
    $moderatorColumns[$norm['name']] = $norm;
  }
}

$gallery = $showcaseId('gallery');
$configRow = $db->fetch_array(
  $db->simple_select(
    'myshowcase_config',
    implode(',', $requiredConfig),
    "showcase_id='{$gallery}'",
    ['limit' => 1]
  )
) ?: [];

$configIssues = [];
foreach ($requiredConfig as $column) {
  if (!array_key_exists($column, $configRow)) {
    $configIssues[] = "config missing {$column}";
    continue;
  }
  if ($configRow[$column] === null) {
    $configIssues[] = "config.{$column} is NULL";
  }
}
$configDefaults = [];
foreach ($requiredConfig as $column) {
  if (array_key_exists($column, $configRow)) {
    $configDefaults[$column] = $configRow[$column];
  }
}

$guestRow = $db->fetch_array(
  $db->simple_select(
    'myshowcase_permissions',
    implode(',', $requiredPermissions),
    "showcase_id='0' AND group_id='1'",
    ['limit' => 1]
  )
) ?: [];
$registeredRow = $db->fetch_array(
  $db->simple_select(
    'myshowcase_permissions',
    implode(',', $requiredPermissions),
    "showcase_id='0' AND group_id='2'",
    ['limit' => 1]
  )
) ?: [];

$groupEPresent = [];
if ($db->table_exists('myshowcase_access_logs')) {
  foreach ($db->show_fields_from('myshowcase_access_logs') as $field) {
    if (!is_array($field)) {
      continue;
    }
    $name = $normalizeField($field)['name'];
    if (in_array($name, ['scope_type', 'scope_id'], true)) {
      $groupEPresent[] = $name;
    }
  }
}

if ($groupEPresent !== []) {
  $issues[] = 'Group E columns present on myshowcase_access_logs: ' . implode(',', $groupEPresent);
}

$auditPayload = [
  'engine' => (string)$db->type,
  'slug_length' => $slugLength,
  'tables' => $tables,
  'config_defaults' => $configDefaults,
  'config_issues' => $configIssues,
  'missing_permission_columns' => $missingPermissionColumns,
  'guest_folder_permissions' => $guestRow,
  'registered_folder_permissions' => $registeredRow,
  'moderator_has_folders_can_manage_column' => isset($moderatorColumns['folders_can_manage']),
  'prohibited_present' => $prohibitedFound,
  'issues' => $issues,
  'metadata_notes' => $metadataNotes,
];