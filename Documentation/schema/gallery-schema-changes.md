# Gallery schema changes

This document describes the database changes planned for gallery-type showcases: category option metadata,
multi-select tags, folders (albums), image variants and password hardening.

Implemented, checked against `Upload/inc/plugins/myshowcase/Plugin/Core.php` (`TABLES_DATA`) and the code:

* the table `myshowcase_field_values` (Group B; read by `Repository/FieldValuesRepository.php`);
* the column `main_prune_age` of `myshowcase_config` and its pruning task (`Upload/inc/tasks/myshowcase.php`;
  [Other approved changes](#other-approved-changes));
* the password column of `myshowcase_config` (`VARCHAR` 255), which the existing schema already satisfies.

Groups A and B field and filter work remain Batch 3+. **Group C (Batch 1):** folder tables, configuration columns, permission
schema, and internal domain services are **implemented** in the plugin; folder UI, routes, visibility enforcement and folder/showcase password grants remain later batches.

Groups A and B field/filter columns in `myshowcase_fields` and `myshowcase_field_data` remain unimplemented. **Group C
folder tables and `myshowcase_config` folder columns are implemented.** Image variants and tags (`myshowcase_attachment_variants`, tags table) are not in `TABLES_DATA`. The status of every item is given in its group and in the [change log](#change-log).

The tables are defined in `Upload/inc/plugins/myshowcase/Plugin/Core.php` (`TABLES_DATA`) and created or altered by
`Upload/inc/plugins/myshowcase/src/Service/SchemaManager.php` when the plugin is activated. How JSON files describe
collections and showcases is documented in [`Upload/inc/plugins/myshowcase/imports/README.md`](../../Upload/inc/plugins/myshowcase/imports/README.md).

Status values used here:

* **Approved — not implemented**: agreed, waiting for its implementation track.
* **Already satisfied by the existing schema**: agreed, and the current schema already provides it; no change is
  needed.
* **Implemented**: agreed and in `TABLES_DATA`.

## Contents

* [Existing schema this builds on](#existing-schema-this-builds-on)
* [How column types are created on each engine](#how-column-types-are-created-on-each-engine)
* [Schema mechanics that affect every group](#schema-mechanics-that-affect-every-group)
* [Group A — Category option metadata](#group-a--category-option-metadata)
* [Group B — Multi-select and tags](#group-b--multi-select-and-tags)
* [Group C — Folders](#group-c--folders)
* [Group D — Image pipeline and attachment variants](#group-d--image-pipeline-and-attachment-variants)
* [Group E — Password hardening](#group-e--password-hardening)
* [Template sets](#template-sets)
* [Other approved changes](#other-approved-changes)
* [Implementation order and dependencies](#implementation-order-and-dependencies)
* [Change log](#change-log)

## Existing schema this builds on

Table names below are given without the board prefix (`mybb_` by default).

| Table | Primary key | Role |
|---|---|---|
| `myshowcase_config` | `showcase_id` | One row per showcase (settings). |
| `myshowcase_collections` | `collection_id` | Field sets ("collections"). |
| `myshowcase_fields` | `field_id` | Fields of a collection; unique `(collection_id, field_key)`. |
| `myshowcase_field_data` | `field_data_id` | Options of select, radio and checkbox fields. |
| `myshowcase_data{showcase_id}` | `entry_id` | Entries of one showcase, one column per field. |
| `myshowcase_attachments` | `attachment_id` | Uploaded files; `public_id` unique. |
| `myshowcase_permissions` | `permission_id` | Group permissions; `showcase_id = 0` holds the global group defaults. |
| `myshowcase_moderators` | `moderator_id` | Showcase moderators and their five flags. |
| `myshowcase_access_logs` | `access_log_id` | Password unlocks and failed attempts. |

Conventions in the existing schema that the new columns follow:

* **Primary keys** are one auto-increment `INT UNSIGNED` column named after the row: `attachment_id`,
  `attachment_history_id`, `attachment_share_id`, `field_data_id`, `entry_history_id` (three log tables use
  `log_id`). No table has a multi-column primary key. A pivot table gets a surrogate key plus a unique key on its
  columns, as `myshowcase_attachments_shared` does (`attachment_share_id`, unique
  `session_attachment_id (session_id, attachment_id)`), like MyBB core tables.
* **Timestamps** are `dateline` (created) and `update_dateline` (changed), type `DATETIME`, for example in
  `myshowcase_attachments`, `myshowcase_comments` and the entry tables. The JSON sync columns use `json_synced_at INT`.
  There are no `created_at` / `updated_at` columns.
* **Authors** are stored in `user_id` (`INT UNSIGNED`), never `created_by` or `uid`.
* **Content status** uses `ContentStatuses` (`src/Enum/ContentStatuses.php`): `0` awaiting approval
  (`AwaitingApproval`), `1` visible (`VisibleApproved`), `2` soft deleted (`SoftDeleted`; `IsDraft` is also `2`).
* **Flags** are `TINYINT UNSIGNED` named `is_*` (`is_enabled`, `is_required`), `enable_*` (`enable_search`,
  `enable_slug`) or `display_in_*` (`display_in_main_page`).
* **Group lists** are `VARCHAR(120)` comma-separated group ids, default `''`, `-1` meaning all groups
  (`allowed_groups_fill`, `allowed_groups_view`).
* **Public identifiers** are a `public_id` column, under that name in every table ([public-id.md](public-id.md)).
  Readable slugs carry the name of their row: `entry_slug_custom`. Parent references name their table:
  `parent_comment_id`.
* **Permission columns** are named `<area>_can_<verb>` (`entries_can_post`, `attachments_can_download`) and are
  declared in three places: the column in `TABLES_DATA['myshowcase_permissions']`, the constant in
  `src/Enum/UserPermissions.php`, and the metadata in `src/Security/PermissionsFactory.php` (plus a parameter of
  `src/Entity/PermissionEntity.php`).
* **Showcase settings** are grouped by a `category` (`general`, `main`, `parser`, `entries`, `comments`,
  `attachments`, `subscriptions`) that also decides the ACP tab; column names start with their category
  (`attachments_thumbnails_width`). The save code lists the categories explicitly
  (`src/Service/AdminManager.php`), so a new category needs code, not only columns.

## How column types are created on each engine

`SchemaManager::columnDefinition()` and `typeSql()` turn a `TABLES_DATA` definition into SQL:

| Definition | MySQL / MariaDB | PostgreSQL | SQLite |
|---|---|---|---|
| `TINYINT` unsigned | `TINYINT UNSIGNED` (0–255) | `smallint` (signed) | `INTEGER` |
| `SMALLINT` unsigned | `SMALLINT UNSIGNED` (0–65535) | `smallint` (signed, **max 32767**) | `INTEGER` |
| `INT` unsigned | `INT UNSIGNED` | `integer` (signed, max 2147483647) | `INTEGER` |
| `INT` (signed) | `INT` | `integer` | `INTEGER` |
| `INT` unsigned, auto-increment, primary key | `INT UNSIGNED NOT NULL AUTO_INCREMENT` + `PRIMARY KEY` | `serial` + `PRIMARY KEY` | `INTEGER PRIMARY KEY` |
| `VARCHAR(n)` | `VARCHAR(n)` | `VARCHAR(n)` | `VARCHAR(n)` (text affinity, length not enforced) |
| `DATETIME` | `DATETIME` | `timestamp` | `DATETIME` |

* `UNSIGNED` is only written on MySQL.
* Every column is `NOT NULL` unless its definition has a `null` key. A nullable column without a `default` is
  created as `NULL` and defaults to NULL on all three engines.
* Integer defaults are written as numbers, other defaults as quoted strings.
* When a `NOT NULL` column without a default is **added** to an existing table, PostgreSQL and SQLite get an empty
  default (`0`, `''` or `'1970-01-01 00:00:00'`). All new columns below have explicit defaults.
* Index names are prefixed with the table name on PostgreSQL and SQLite (hashed above 63 characters). MySQL adds
  indexes with `ALTER TABLE … ADD [UNIQUE] KEY`; PostgreSQL and SQLite use `CREATE [UNIQUE] INDEX`.

## Schema mechanics that affect every group

* **Activation is the upgrade path.** `pluginActivation()` (`admin.php`) adds missing tables and columns
  (`dbVerifyTables(TABLES_DATA, false)`), then runs the "RUN UPDATES" block, then creates indexes including the
  unique ones (`dbVerifyIndexes`). Backfills that must run before a unique index belong in the "RUN UPDATES" block.
* **Unique indexes are skipped when duplicates exist.** `SchemaManager::verifyIndexes()` counts duplicates first and
  shows a warning instead of creating the index; the index is tried again on the next activation.
* **No multi-column primary keys.** `SchemaManager::schemaOf()` keeps one primary-key column (the last one with
  `primary_key`), and `createTableSql()` writes `PRIMARY KEY (<one column>)`. The new tables
  `myshowcase_field_values`, `myshowcase_folder_entries` and `myshowcase_attachment_variants` therefore each get an
  auto-increment surrogate key (`INT UNSIGNED`, `auto_increment`, `primary_key`) and declare their composite
  uniqueness in `unique_keys`, with extra lookups in `keys`. `SchemaManager` needs no change for this.
* **Entry ids are only unique within one showcase.** Each showcase has its own `myshowcase_data{showcase_id}` table
  with its own `entry_id` sequence, and one collection (and its fields) can be used by several showcases. Any table
  that stores an `entry_id` must also identify the showcase, directly or through a row that belongs to one showcase.
* **Attachment ids are unique across showcases.** All showcases share one `myshowcase_attachments` table with one
  auto-increment `attachment_id`; `showcase_id` is an ordinary column of it.
* **JSON exposure is automatic.** `JsonSchema` (`src/Service/JsonSync/JsonSchema.php`) turns every typed,
  non-auto-increment column of `myshowcase_config`, `myshowcase_fields` and `myshowcase_field_data` into an allowed
  JSON key, except the columns in its exclusion lists. `JsonValidator` accepts integers (TINYINT, SMALLINT,
  MEDIUMINT, INT, from 0 to the unsigned maximum of the column type, so widening a column widens the accepted range)
  and VARCHAR/CHAR (up to `max`, else `size`); any other type is rejected. A new column on these three tables is
  therefore a new JSON key unless it is excluded. Other tables are not synced.
* **Group-list columns in JSON.** `JsonSchema::GROUP_COLUMNS` (today `allowed_groups_fill`, `allowed_groups_view`)
  holds the field columns that store group lists, because group ids differ between boards:
  * `JsonValidator` accepts only the string `"all"` for them (error `can only be "all"`);
  * `JsonPlanner::fieldColumns()` stores `"all"` as `-1`;
  * `JsonExporter` writes `"all"` when the stored list contains `-1` and omits the key otherwise;
  * on options (`myshowcase_field_data`) both group columns are excluded from `JsonSchema::optionColumns()`, and an
    option whose group list is empty follows its field.
* **Group restrictions are board-local (D148).** A JSON file carries `"all"` or no group key for these columns and never a group id.
  A restricted field is written without the key, and the export's count of restricted fields is shown on the ACP's JSON page.

---

## Group A — Category option metadata

**Status: Approved — not implemented.** Implementing track: **T1** (option metadata), with **T3** (category filter
bar) using `display_in_filter_bar`.

### Purpose

Give dropdown options what a gallery category needs: a URL slug, a parent for subcategories, an image, a
description and an active flag, and let a field show option images and act as a filter bar on the main list.

### Decisions this group follows

* Entries keep storing the `field_data_id` of the chosen option (decision 5a). `value_id` is the stable key used by
  JSON files.
* Hierarchy depth is unlimited in the data; the first UI shows two levels. Filtering by a parent includes all its
  descendants.

### `myshowcase_field_data` — new columns

| Column | Type | Null | Default | Meaning |
|---|---|---|---|---|
| `value_slug` | VARCHAR(100) | NOT NULL | `''` | URL-safe key of the option, unique per field after the backfill. |
| `parent_field_data_id` | INT UNSIGNED | NOT NULL | `0` | `field_data_id` of the parent option in the same field; `0` = top level. |
| `image` | VARCHAR(255) | NOT NULL | `''` | Image path relative to the board root. |
| `description` | VARCHAR(500) | NOT NULL | `''` | Description of the option. |
| `is_enabled` | TINYINT UNSIGNED | NOT NULL | `1` | `0` hides the option from forms and filters; entries that use it keep it. |

Existing columns of the table: `field_data_id` (PK), `collection_id`, `field_id`, `field_key`, `value_id`
(VARCHAR(120), default `0`, marked "todo, drop" in `Core.php`), `value` (VARCHAR(120)), `display_style`
(VARCHAR(200)), `display_order` (SMALLINT UNSIGNED), `allowed_groups_fill`, `allowed_groups_view`.

The names follow the existing conventions: the slug carries the name of the option value (`value_id`, `value`,
`value_slug`), the parent reference names its table (`parent_field_data_id`, like `parent_comment_id`), and the
enable flag is `is_enabled`, as on fields and showcases.

### Indexes

| Index | Columns | Kind | Notes |
|---|---|---|---|
| (new) | `(field_id, value_id)` | UNIQUE | Created only after the backfill. `Core.php` has a commented-out `set_field_value_id` key on `(collection_id, field_id, value_id)`; `field_id` already implies the collection, so the approved key replaces it. |
| (new) | `(field_id, value_slug)` | UNIQUE | Created only after the backfill. |
| (new) | `(field_id, parent_field_data_id)` | INDEX | Children of an option. |

### `myshowcase_fields` — new columns

| Column | Type | Null | Default | Meaning |
|---|---|---|---|---|
| `display_option_image` | TINYINT UNSIGNED | NOT NULL | `0` | Render option images on cards and chips, and use them as category covers. |
| `display_in_filter_bar` | TINYINT UNSIGNED | NOT NULL | `0` | Show the field as a filter bar on the main list. |

Both follow the `display_*` / `display_in_*` naming of field flags (`display_in_main_page`).

### Engine mapping

`VARCHAR(n)` columns are `VARCHAR(n)` everywhere (no length check on SQLite). `INT UNSIGNED` is `INT UNSIGNED` /
`integer` / `INTEGER`; `TINYINT UNSIGNED` is `TINYINT UNSIGNED` / `smallint` / `INTEGER`. The unique index on
`(field_id, value_slug)` is at most 4 + 400 bytes on MySQL utf8mb4, within InnoDB's key limit.

### Migration and backfill

Runs in the "RUN UPDATES" block of activation, before `dbVerifyIndexes`, and changes nothing on a second run:

1. **`value_id`**: per field, read the options ordered by `display_order, field_data_id`. Keep every `value_id` that
   is a positive integer and not yet used in that field; give each empty, `0`, non-numeric or duplicate one the next
   free integer (highest used + 1).
2. **`value_slug`**: per field, in the same order, set an empty slug to the slug of `value` (lower case, URL-safe,
   the plugin's `StringUtil` slug rules); if that is empty use `option-{field_data_id}`; if it is already used in the
   field append `-2`, `-3`, ….
3. `parent_field_data_id`, `image`, `description` and `is_enabled` start at their defaults.
4. `dbVerifyIndexes` then creates the unique indexes. If duplicates remain (for example rows added by hand), the
   index is skipped with a warning and retried on the next activation.

Changing stored `value_id` values is a stored-value change; JSON files reference options by `value_id`.

### JSON sync exposure

* Automatic option keys (integer/VARCHAR): `value_slug`, `image`, `description`, `is_enabled`.
* **Exclude `parent_field_data_id`** from `JsonSchema::optionColumns()`: it holds a board-local `field_data_id` and is
  never exported. A JSON option references its parent through a new key **`parent_value_id`**, holding the parent's
  `value_id` in the same field. The applier resolves it in a second pass, after every option of the field exists,
  and the validator checks that the parent exists in the same field and that there is no cycle. The exporter writes
  `parent_value_id` from the parent row's `value_id`. `parent_value_id` is not a column; it is a JSON schema
  addition of track T1.
* Automatic field keys: `display_option_image`, `display_in_filter_bar`.
* `JsonLock` already locks the option columns a file sets; the new keys are locked the same way.

### Permissions

None.

### Dependencies

None before it. Group B builds on it.

---

## Group B — Multi-select and tags

**Status: Partly implemented.** The table `myshowcase_field_values` is in `TABLES_DATA` and read by `FieldValuesRepository`. The
other Group B changes are not implemented. Implementing tracks: **T2** (multi-select storage) and **T2b** (creatable tags with
moderation).

### Purpose

Let a field hold several options (tags), stored so that filtering and counting by option use indexes, and let
permitted groups create new options that are moderated before others see them.

### New table `myshowcase_field_values`

| Column | Type | Null | Default | Meaning |
|---|---|---|---|---|
| `field_value_id` | INT UNSIGNED, auto-increment | NOT NULL | — | Primary key. |
| `showcase_id` | INT UNSIGNED | NOT NULL | — | Showcase of the entry. |
| `entry_id` | INT UNSIGNED | NOT NULL | — | Entry (row of `myshowcase_data{showcase_id}`). |
| `field_id` | INT UNSIGNED | NOT NULL | — | Field. |
| `value_id` | VARCHAR(120) | NOT NULL | `''` | Value of the chosen option (decision D185: the stable token of the option, not its board-local `field_data_id`). |

| Key | Columns | Kind |
|---|---|---|
| primary | `field_value_id` | PRIMARY KEY |
| (new) | `(showcase_id, entry_id, field_id, value_id)` | UNIQUE |
| (new) | `(field_id, value_id, showcase_id)` | INDEX |

This table is the source of truth for multi-value fields. The entry column of the field keeps a cache: the value ids
of the entry joined by `,` in option order, written in the same transaction (decision D61). The cache is never read for
permissions, validation, filtering, export or display: those read the child rows. A value id never contains `,`, because
a value id is a whole number (the ACP and the JSON file set it so).

The unique key starts with `showcase_id` because `entry_id` is only unique within one showcase, and a collection's
fields can serve several showcases: without it, two showcases that share a collection could produce the same
`(entry_id, field_id, field_data_id)` for different entries. The index serves filtering and counting entries by
option within a showcase.

Engine mapping: `showcase_id`, `entry_id` and `field_id` are `INT UNSIGNED` / `integer` / `INTEGER`; `value_id` is
`VARCHAR(120)` on all engines; `field_value_id` is `serial` on PostgreSQL and `INTEGER PRIMARY KEY` on SQLite.

### Several files in one field (decisions D61, D197, D199)

A file field with `allow_multiple_values` = 1 takes up to ten files. The files are the rows of `myshowcase_attachments` with
their `field_id` and `entry_id`; the new column `display_order` (INT UNSIGNED, default 0) gives their order, 1 upwards, in
upload order. The data column of such a field holds only a cache: the ids of its files in display order, joined by `,`,
written in the same transaction as the links and the order. The cache is never read for logic. The rule is one util,
`MultipleChoiceUtil` (`MAX_FILES` = 10 is its one cap, because the plugin has no per-field file count). No migration is written
(decision D129 A): a board created before this change is recreated.

The new field property `file_types` (VARCHAR(120), default `''`) names the extensions a file field takes; empty takes every
type of the showcase. It is refused at the upload and at the import before anything is written.

### `myshowcase_fields` — multiple values reuse `allow_multiple_values`

Multi-select uses the existing column `allow_multiple_values TINYINT UNSIGNED NOT NULL DEFAULT 0`; no new flag is
added (decision D184). It is editable in the ACP field form and is already a JSON field key. A checkbox field is always
multi-valued; a select field is multi-valued when the flag is 1; radio and the other types are single-valued and ignore
the flag (D131). A multi-valued field must have the database type `text` (decision D187): the field form and the JSON
validator refuse any other type, and changing the flag of a select is refused while an entry holds a value (D180).

### `myshowcase_fields` — new columns

| Column | Type | Null | Default | Meaning |
|---|---|---|---|---|
| `enable_option_create` | TINYINT UNSIGNED | NOT NULL | `0` | Permitted groups may create new options from the entry form. |
| `allowed_groups_create` | VARCHAR(120) | NOT NULL | `''` | Comma-separated usergroup ids allowed to create options; `-1` = all groups. |

Both follow the existing conventions: `enable_*` for field flags, and `VARCHAR(120)` `allowed_groups_*` group lists.

### `myshowcase_field_data` — new columns

| Column | Type | Null | Default | Meaning |
|---|---|---|---|---|
| `status` | TINYINT UNSIGNED | NOT NULL | `1` | `ContentStatuses` value: `0` awaiting approval, `1` visible (approved), `2` soft deleted. |
| `user_id` | INT UNSIGNED | NOT NULL | `0` | Creator; `0` = administrator or JSON file. Lets creators see their own pending tags. |

`status` uses the entry status constants exactly (`ContentStatuses::AwaitingApproval`, `VisibleApproved`,
`SoftDeleted`). A rejected user-created tag becomes soft deleted (`2`) and is purged later by a task. No existing
task does this: the only plugin task, `task_myshowcase()` (`Upload/inc/tasks/myshowcase.php`), prunes entries older
than a showcase's `main_prune_age` ([Other approved changes](#other-approved-changes)). Purging soft-deleted options is
new work of track T2b.

### Migration and backfill

* Existing option rows get `status = 1` and `user_id = 0` (column defaults).
* No migration (decision D129 A): a board with checkbox or multiple-choice columns of the old type is recreated.
* Existing fields keep `allow_multiple_values` as it is, so nothing changes until an administrator enables it on a
  select or checkbox field.

### JSON sync exposure

* `allow_multiple_values` is already a field key.
* Automatic field key: `enable_option_create`.
* `allowed_groups_create` is added to `JsonSchema::GROUP_COLUMNS` and follows the
  [group-list rule](#schema-mechanics-that-affect-every-group): only `"all"` is accepted, stored as `-1`, and exported
  as `"all"` only when the stored list contains `-1`.
* **Exclude `status` and `user_id`** from `JsonSchema::optionColumns()`: they are board-local.
* User-created (board-local) options are never exported or locked; the exporter skips rows with `user_id > 0`
  or `status <> 1`.
* Deleting options that a JSON file manages is refused in the ACP (decision N11a, track **T0c**).
* `myshowcase_field_values` is not synced.

### Permissions

Creating options is controlled per field by `enable_option_create` and `allowed_groups_create`; new options are
pending unless the user may bypass moderation (`can_bypass_moderation`, an existing permission column).

### Cleanup

Rows of `myshowcase_field_values` must be deleted when their entry, field or option is deleted. **Prerequisite:** the
entry-deleted event is broken today. `EntryDeletedEvent` is only dispatched by inline moderation; its listeners use an
undefined `$this->context`; and pruning, user deletion and showcase deletion delete entries without dispatching it
(`src/Event/Listener/EntryDeleted*Listener.php`, `Plugin/Functions.php`, `Hooks/Shared.php`, `inc/tasks/myshowcase.php`).

### Dependencies

After group A (option slugs and unique `value_id`), and after the entry-deleted event repair.

---

## Group C — Folders (flat, T5 Batch 1)

**Status: Batch 1 implemented** (folder tables, configuration, permissions schema, domain services, and Batch 1 tests). **Batch 2+ pending:**
authorization, scoped access logs, routes, ACP, templates. Implementing track: **T5**.

### Purpose

Flat folders (albums, playlists, …) within one showcase: each folder belongs to one showcase and one owner (`user_id`
&gt; 0). No nesting, no shared ownerless folders, no cached entry counts, no cover images in T5. The per-showcase label
(`folders_label_singular` / `folders_label_plural`) is configured on the showcase; never call folders "collections".

### Approved flat design (Batch 1)

* **Public identifier:** `public_id` (`VARCHAR(slugLength)`), globally unique, from `StringUtil::generatePublicId()`; not
  `folder_slug` and not derived from the folder name.
* **Visibility:** `0` public, `1` members, `2` private (stored only in Batch 1; enforcement in Batch 2).
* **Password column:** `VARCHAR(255)` default `''`; hash and grants deferred to Batch 2 (with `scope_type` / `scope_id` on
  access logs — **not** added in Batch 1).
* **Membership:** `myshowcase_folder_entries`; an entry may appear in several folders when
  `folders_multiple_membership = 1`.

### Table `myshowcase_folders` (implemented)

| Column | Type | Null | Default | Meaning |
|---|---|---|---|---|
| `folder_id` | INT UNSIGNED, auto-increment | NOT NULL | — | Primary key. |
| `public_id` | VARCHAR(slugLength) | NOT NULL | — | Stable public identifier. |
| `showcase_id` | INT UNSIGNED | NOT NULL | — | Showcase. |
| `user_id` | INT UNSIGNED | NOT NULL | — | Owner; must be a real user (&gt; 0). |
| `name` | VARCHAR(120) | NOT NULL | *(none in logical schema; portable installs may show `DEFAULT ''` in engine metadata)* | Display name. |
| `description` | VARCHAR(500) | NOT NULL | `''` | Description. |
| `visibility` | TINYINT UNSIGNED | NOT NULL | `0` | `0` / `1` / `2` (see above). |
| `password` | VARCHAR(255) | NOT NULL | `''` | Reserved for Batch 2 hashing. |
| `display_order` | INT | NOT NULL | `0` | Order among this owner's folders in the showcase. |
| `dateline` | DATETIME | NOT NULL | — | Created. |
| `update_dateline` | DATETIME | NULL | NULL | Last changed. |

| Key | Columns | Kind |
|---|---|---|
| primary | `folder_id` | PRIMARY KEY |
| `public_id` | `public_id` | UNIQUE |
| `folder_owner_order` | `(showcase_id, user_id, display_order)` | INDEX |
| `folder_user_id` | `user_id` | INDEX |

**Excluded from Batch 1:** `folder_slug`, `parent_folder_id`, `entry_count`, `cover_entry_id`, `cover_attachment_id`.

### Table `myshowcase_folder_entries` (implemented)

| Column | Type | Null | Default | Meaning |
|---|---|---|---|---|
| `folder_entry_id` | INT UNSIGNED, auto-increment | NOT NULL | — | Primary key. |
| `folder_id` | INT UNSIGNED | NOT NULL | — | Folder. |
| `entry_id` | INT UNSIGNED | NOT NULL | — | Entry in the folder's showcase data table. |
| `display_order` | INT | NOT NULL | `0` | Order inside the folder. |
| `dateline` | DATETIME | NOT NULL | — | When added. |

| Key | Columns | Kind |
|---|---|---|
| primary | `folder_entry_id` | PRIMARY KEY |
| `folder_entry_uq` | `(folder_id, entry_id)` | UNIQUE |
| `folder_entry_entry` | `entry_id` | INDEX |

### `myshowcase_config` — folder columns (Batch 1)

| Column | Default | Meaning |
|---|---|---|
| `folders_enabled` | `0` | Folders off until Batch 3+ enables UI. |
| `folders_label_singular` | `''` | Custom singular label. |
| `folders_label_plural` | `''` | Custom plural label. |
| `folders_multiple_membership` | `1` | Several folders per entry. |
| `folders_max_per_user` | `0` | Cap per owner; `0` = unlimited. |

Category `folders` for ACP is **Batch 4**; columns sync through JSON like other showcase settings.

### Permissions (Batch 1 schema)

`myshowcase_permissions`: `folders_can_create`, `folders_can_add_others_entries`, `folders_can_set_password` (column
default `0`). Fresh global rows from `PermissionsRepository::seedMissingGlobalRows()` keep guests at `0`/`0`/`0`; MyBB's
registered usergroup (gid 2) is seeded with `folders_can_create = 1` and `folders_can_set_password = 1` via
`PermissionsRepository::globalGroupOverrides()`. **`folders_can_manage` is only on `myshowcase_moderators`.**

Multiple-membership limits apply **per folder owner** within one showcase: an entry may belong to several folders owned by
the same user only when `folders_multiple_membership` allows it.

Batch 1 domain mutations run inside a single outer SQL transaction per call. An internal
`FolderConnectionTransactionCoordinator` (not public API) binds ownership to the physical write connection MyBB uses
(PDO on `write_link` for PDO drivers, inner PDO behind SQLite's `dbpdoEngine` wrapper, native `mysqli` on `DB_MySQLi`, and
legacy PostgreSQL on `DB_PgSQL`'s `PgSql\Connection`), not to a single `FoldersRepository` instance. The registry stores
the acquiring repository object identity (not recycled `spl_object_id` values). At most one folder-owned transaction may be
active per connection; only that repository may `COMMIT` or `ROLLBACK`. Nested `begin()` on the same repository is refused.
A second repository on the same connection is refused before any conflicting `START TRANSACTION` / `BEGIN`. Externally
opened transactions are detected with the mechanisms below; **indeterminate** state fails closed. `COMMIT` / `ROLLBACK`
clear ownership only after the driver reports a non-active transaction; when start or release cannot be confirmed the
repository attempts a safe `ROLLBACK` before surfacing failure. Failed release on a recoverable folder-owned transaction
triggers owner recovery `ROLLBACK` before marking the connection unusable. This is connection ownership only; cross-connection
ordering still relies on `BEGIN IMMEDIATE` (SQLite), showcase configuration row locks, and user-row locks. `FoldersManager`
propagates acquisition failures as exceptions and rolls back on errors after a write.

MyBB selectable drivers (`inc/src/Maintenance/functions_db.php`, `inc/init.php` `match`) map `sqlite` → `DB_SQLite`,
`mysql_pdo` → `MysqlPdoDbDriver`, `pgsql_pdo` → `PostgresPdoDbDriver`, `mysqli` → `DB_MySQLi`, and `pgsql` → `DB_PgSQL`.
`bin/cli install` with `getAvailableDatabaseDriversData(false)` offers PDO-first engines (`mysql` / `pgsql` / `sqlite`);
legacy `mysqli` and `pgsql` remain valid configured types. Transaction observation: write `PDO` + `PDO::inTransaction()`; `mysqli` nested `SAVEPOINT` probe on `write_link` using a
collision-resistant generated name (`msc_ftx_<hex>`): successful `RELEASE SAVEPOINT` ⇒ active transaction; MySQL errno
`1305` after a successful `SAVEPOINT` ⇒ idle; any other probe failure ⇒ **indeterminate** (probe does not disturb
external savepoints).
Legacy PostgreSQL uses `pg_transaction_status()` on `PgSql\Connection` after bounded `pg_connection_busy` polling;
inspection is refused when busy state cannot be cleared within the harness limit and results are not drained externally.
`IDLE` ⇒ idle; `INTRANS`/`INERROR`/`ACTIVE` ⇒ active; `UNKNOWN` or inspection failure ⇒ **indeterminate**). Probes
must not disturb externally owned savepoints. Failed acquisition/release recovery issues
`ROLLBACK` only while folder ownership is registered and marks the connection unusable when `ROLLBACK` fails or state stays
non-idle. Unrecognized write surfaces remain **indeterminate**.

| Config / CLI engine | MyBB driver class | Verified R11 (scratch) | Transaction-state mechanism |
|---|---|---|---|
| `sqlite` | `DB_SQLite` | yes | Inner PDO + `PDO::inTransaction()`; `BEGIN IMMEDIATE` lock |
| `mysql` (PDO install) | `MysqlPdoDbDriver` | yes | Write PDO + `PDO::inTransaction()` |
| `pgsql` (PDO install) | `PostgresPdoDbDriver` | yes | Write PDO + `PDO::inTransaction()` |
| `mysqli` | `DB_MySQLi` | yes (scratch config switch after PDO install) | SAVEPOINT/RELEASE probe on write `mysqli` |
| `pgsql` (legacy ext) | `DB_PgSQL` | yes (R11 68/68; scratch config switch after PDO install) | Synchronized `pg_transaction_status()` on `PgSql\Connection` |

Scratch `insertEntry()` passes `insert_id=false` to `insert_query()` when the fixture assigns `entry_id`
explicitly, avoiding `DB_PgSQL::insert_id()` / `currval` for fixed cross-showcase IDs (gate-verified fixture-only
correction).

On SQLite, transaction-state observation uses the inner PDO `inTransaction()` signal on the write link; contested
`BEGIN IMMEDIATE` paths may surface `SQLITE_BUSY` without a guaranteed final statement or commit state (historical
concurrency evidence limitation). Successful `BEGIN IMMEDIATE` acceptance is verified when the driver does not reject the start statement.
MySQL and PostgreSQL PDO acquisition additionally requires an active transaction state after the start statement; failed
confirmation rolls back an unconfirmed start. Conflicting external transactions are refused when state is active before
acquisition, or when SQLite rejects a second `BEGIN IMMEDIATE` on the same connection. No production test hooks are used;
R11 automatic rollback includes manager `reorderFolders()` with a test-only `FoldersRepository` subclass (fixture only)
and `createFolder()` refusal after the showcase-configuration lock write inside `withShowcaseLock()`.
The showcase configuration row is locked with a no-op `UPDATE` on every engine (SQLite `BEGIN IMMEDIATE`, MySQL InnoDB
row lock, PostgreSQL row lock). Callbacks that return `false` roll back; partial folder or membership reorders are not left
applied. Lifecycle cleanup uses the same lock boundary (`deleteForEntryWithShowcaseLock`, `deleteForShowcaseWithLock`,
`deleteForUsersWithLock`).

Integrity reporting lists `folder_entries_without_entry` for a missing entry in the folder's showcase. When the same
numeric `entry_id` exists in another showcase's data table, the report adds an informational
`folder_entries_possible_cross_showcase` hint (not proof of mis-association).

### Deferred to Batch 2

* `myshowcase_access_logs.scope_type` and `scope_id`.
* Folder password verification and grants.
* Effective moderator resolution for `folders_can_manage`.

### JSON sync

* The five `folders_*` showcase columns are automatic JSON keys.
* Folder rows and folder entries are not exported.

### Dependencies

Showcase password hardening (PW1, done). Entry deletion dispatches `EntryDeletedEvent` (memberships cleaned in Batch 1).

---

## Group D — Image pipeline and attachment variants

**Status: Approved — not implemented.** Implementing track: **T6** (image pipeline).

### Purpose

Keep every uploaded file as the private original and serve generated copies: thumbnails, a medium size and a display
copy that is stripped of metadata (EXIF, GPS) and optionally watermarked.

### Design

* **Type-agnostic.** Generation goes through a generator registry keyed by MIME type.
  * Version 1 ships one generator for raster images (JPEG, PNG, GIF, WebP) using GD, and Imagick when it is
    available.
  * SVG gets no variants and is never resized (blocked, or download-only, by default).
  * Other types get no variant rows. Future generators (for example the first page of a PDF or a video poster frame)
    need no schema change.
* **Display fallback:** display → medium → thumb → file-type icon.
* **Deferred generation:** generation may run in a MyBB task (`status` pending → ready or failed).
* **The attachment row stays the original.** There is no "original" variant row. Originals are private and served
  through a permission-checked endpoint.

### New table `myshowcase_attachment_variants`

| Column | Type | Null | Default | Meaning |
|---|---|---|---|---|
| `variant_id` | INT UNSIGNED, auto-increment | NOT NULL | — | Primary key. |
| `attachment_id` | INT UNSIGNED | NOT NULL | — | Original attachment. |
| `variant` | VARCHAR(20) | NOT NULL | — | `thumb`, `medium`, `display`. |
| `file_name` | VARCHAR(255) | NOT NULL | `''` | Stored file of the variant. |
| `width` | INT UNSIGNED | NULL | NULL | Width in pixels; NULL until generated or when not applicable. |
| `height` | INT UNSIGNED | NULL | NULL | Height in pixels. |
| `file_size` | INT UNSIGNED | NOT NULL | `0` | Bytes. |
| `mime_type` | VARCHAR(100) | NOT NULL | `''` | MIME type of the variant. |
| `status` | TINYINT UNSIGNED | NOT NULL | `0` | `0` pending, `1` ready, `2` failed. |
| `dateline` | DATETIME | NOT NULL | — | When the variant was written (existing convention). |

| Key | Columns | Kind |
|---|---|---|
| primary | `variant_id` | PRIMARY KEY |
| (new) | `(attachment_id, variant)` | UNIQUE |
| (new) | `status` | INDEX |

The unique key needs no `showcase_id`: attachment ids are unique across showcases (one `myshowcase_attachments`
table with one auto-increment `attachment_id`). `variant_id` is `serial` on PostgreSQL and `INTEGER PRIMARY KEY` on
SQLite.

**Nullable `width` / `height`.** A definition with a `null` key and no `default` is created as a nullable column
defaulting to NULL on MySQL, PostgreSQL and SQLite (`SchemaManager::columnDefinition()`); the column-change planner
compares nullability as well. The JSON validator is not involved: this table is not synced. Code that reads these
columns must accept NULL (the plugin's cache layer skips NULL values, `CacheManager::update(Config)` does so for
`attachments_watermark_file`).

### `myshowcase_config` — new columns

All in the existing `attachments` category.

| Column | Type | Null | Default | Meaning |
|---|---|---|---|---|
| `attachments_medium_width` | SMALLINT UNSIGNED | NOT NULL | `1280` (suggested) | Medium box width. |
| `attachments_medium_height` | SMALLINT UNSIGNED | NOT NULL | `1280` (suggested) | Medium box height. |
| `attachments_strip_metadata` | TINYINT UNSIGNED | NOT NULL | `1` | Strip EXIF/GPS from generated copies. |
| `attachments_watermark_enable` | TINYINT UNSIGNED | NOT NULL | `0` | Watermark the display copy. |
| `attachments_watermark_opacity` | TINYINT UNSIGNED | NOT NULL | `50` | Opacity, 0–100. |

### `myshowcase_config` — changed existing columns

| Column | Today | After | Meaning |
|---|---|---|---|
| `attachments_thumbnails_width` | TINYINT UNSIGNED, default 200, ACP `max` 255 | SMALLINT UNSIGNED, default 200 | Thumbnail box width; the 255 px cap goes away. |
| `attachments_thumbnails_height` | TINYINT UNSIGNED, default 200, ACP `max` 255 | SMALLINT UNSIGNED, default 200 | Thumbnail box height. |
| `attachments_watermark_file` | VARCHAR(50), nullable, default `''` | VARCHAR(255), nullable, default `''` | Watermark image path relative to the board root. |

Kept unchanged: `attachments_watermark_location` (TINYINT UNSIGNED, default 1) is the watermark position. Its values
are `WatermarkLocations` (`AttachmentsManager::WATERMARK_LOCATION_*`), placed by `AttachmentsManager` with a 5 px
margin:

| Value | Constant | Position |
|---|---|---|
| `1` | `LowerLeft` | Bottom left corner. |
| `2` | `LowerRight` | Bottom right corner. |
| `3` | `Center` | Centred horizontally and vertically. |
| `4` | `UpperLeft` | Top left corner. |
| `5` | `UpperRight` | Top right corner. |

Activation sets any other stored value to `0` (`admin.php`, "RUN UPDATES"), which matches no position. Today the
upload code watermarks the stored original itself, when the upload asks for it, the uploader's group has
`attachments_watermark_images` and the watermark file exists; with this group the watermark moves to the display
copy.

Sizes: SMALLINT is signed on PostgreSQL (max 32767), while the JSON validator takes its range from the column type
and accepts up to 65535 for SMALLINT. Give the size columns (the widened thumbnail columns and the medium sizes) an
ACP form maximum well below 32767, for example 10000; the form `max` does not limit JSON values.

**Migration on each engine.** Widening is a type change that `SchemaManager` applies during activation:

* MySQL / MariaDB: `ALTER TABLE … MODIFY` to `SMALLINT UNSIGNED` and `VARCHAR(255)`.
* PostgreSQL: TINYINT and SMALLINT are both created as `smallint`, so the thumbnail columns need no change;
  `attachments_watermark_file` gets `ALTER COLUMN … TYPE VARCHAR(255)`.
* SQLite: both integer types are `INTEGER`, so the thumbnail columns need no change; the declared `VARCHAR(255)` is
  applied by the table rebuild (`sqliteRebuildStatements()`), and the length is not enforced either way.

Existing values are kept: thumbnail sizes are at most 255, watermark paths at most 50 characters. The JSON
validator's accepted range for the thumbnail columns widens from 0–255 to 0–65535 automatically.

### `myshowcase_permissions` — new column

| Column | Type | Default intent | Meaning |
|---|---|---|---|
| `attachments_can_download_original` | TINYINT UNSIGNED NOT NULL | `0` for guests and registered, `1` for moderators and administrators | Download the private original instead of the display copy. |

The name follows the existing `attachments_can_download`. Per-group defaults need the same activation update as the
folder permissions (see group C).

### Migration and backfill

* No existing data changes. Existing attachments get variant rows when the rebuild tool or the task generates them;
  today's `thumbnail_name` keeps working until then.
* The widened thumbnail and watermark-file columns keep their values.

### JSON sync exposure

* Automatic showcase keys: `attachments_medium_width`, `attachments_medium_height`, `attachments_strip_metadata`,
  `attachments_watermark_enable`, `attachments_watermark_opacity`.
* `attachments_thumbnails_width`, `attachments_thumbnails_height` and `attachments_watermark_location` are already
  showcase keys.
* `attachments_watermark_file` stays excluded (`JsonSchema::SHOWCASE_EXCLUDED`): it is a board path.
* `myshowcase_attachment_variants` is not synced.

### Dependencies

Independent of A, B, C and E. Needs the entry-deleted event repair so that variants and files are removed with their
attachment.

---

## Group E — Password hardening

**Status: Approved — not implemented**, except the width of `myshowcase_config.password`: **Already satisfied by the
existing schema**. Implementing track: **PW1** (password gate fixes), followed by **PW2** (scoped gate used by
group C).

### Purpose

Store showcase (and later folder) passwords as hashes, revoke unlocks when a password changes, and give guests their
own unlocks.

### `myshowcase_config.password`

* **Column width: Already satisfied by the existing schema.** The column is already
  `VARCHAR(255) NOT NULL DEFAULT ''` (`Core.php`), so no widening is done; a `password_hash()` value fits.
* The ACP shows set / change / clear and never the value. Today it is a plain text box that shows the stored value.
* Existing plain-text passwords are hashed during activation. **Idempotency:** a value is treated as already hashed
  when `password_get_info($value)['algo']` is not null (bcrypt `$2y$…`, Argon2 `$argon2…`); only other non-empty
  values are hashed. Running activation again changes nothing.
* JSON already excludes `password` (`JsonSchema::SHOWCASE_EXCLUDED`).

### `myshowcase_access_logs` — new columns

| Column | Type | Null | Default | Meaning |
|---|---|---|---|---|
| `password_fingerprint` | VARCHAR(64) | NOT NULL | `''` | Fingerprint of the stored password hash at unlock time (for example a SHA-256 hex digest); a changed password no longer matches, which revokes the unlock. |
| `session_id` | VARCHAR(32) | NOT NULL | `''` | MyBB session id of the visitor, so a guest's unlock is not shared with all guests. Matches `sessions.sid VARCHAR(32)`. |

Existing rows keep empty values and no longer match after the upgrade, so visitors enter the password again once.

### Related open decisions

* **N6** — brute-force limiting (count failed attempts per user or IP in a time window).
* **N7** — CSRF token on the unlock form.
* **N8** — type of the unlock timestamp: `myshowcase_access_logs.dateline` is `DATETIME`, but the gate writes and
  compares a Unix timestamp.

### JSON sync exposure

None (`myshowcase_access_logs` is not synced; `password` is excluded).

### Dependencies

Before group C reuses the gate.

---

## Template sets

**No schema change.**

* `myshowcase_config.custom_template_prefix` (VARCHAR(50), default `''`) selects a folder under
  `Upload/inc/plugins/myshowcase/view/templates/`.
* `RenderManager::templateGet()` renders `<prefix>/<name>.twig` when it exists and the global
  `@ext.myshowcase/<name>.twig` otherwise. Templates included from another template always come from the global set.
* The column is excluded from JSON files (`JsonSchema::SHOWCASE_EXCLUDED`).
* The ACP chooses the set from a dropdown (`FormTypes::SelectTemplateSet`, delivered in track G1), both on the
  General tab of a showcase and when a showcase is created from a JSON file:
  * The options are "Global templates (none)" (the empty value) and every folder of `view/templates/` whose name is
    already a normalized template prefix, lower case letters and digits (`ShowcaseService::templateSets()`).
  * A stored prefix whose folder was removed stays selected and is listed as "<name> (missing)"
    (`SelectableLists::templateSetsList()`); the showcase renders with the global templates and saving keeps it.
  * `ShowcaseService::validate()` refuses a new value that is not one of the folders
    (`myshowcase_admin_error_invalid_template_set`) and a set another showcase already uses.

## Other approved changes

**Status: Implemented.**

### `myshowcase_config` — `main_prune_age`

| Column | Type | Null | Default | Meaning |
|---|---|---|---|---|
| `main_prune_age` | SMALLINT UNSIGNED | NOT NULL | `0` | Days after an entry's creation (`dateline`) before the task deletes it; `0` turns pruning off. |

* Category `main`: a number on the Main tab of the ACP showcase form, maximum 3650.
* `task_myshowcase()` deletes, for every enabled showcase with a positive age, each entry whose `dateline` is older
  than the age, through `EntriesManager::deleteEntry()`, so the entry-deleted event removes its comments, files and
  subscriptions. Soft-deleted and unapproved entries are included.
* JSON sync: a showcase key like the other `myshowcase_config` columns (`JsonSchema::showcaseColumns()`); exported when
  it is not `0`.
* It replaces the `prune_time` setting of older versions, which had no column.

## Implementation order and dependencies

| Order | Work | Track | Needs |
|---|---|---|---|
| 1 | Repair the entry-deleted event (dispatch on every delete path, fix the listeners) — **done** (track G2: `EntriesManager::deleteEntry()` dispatches `EntryDeletedEvent` with the showcase, entry and author ids; the listeners are registered by `Showcase`) | prerequisite | — |
| 2 | Group E — password hardening | PW1 | — |
| 3 | Scoped password gate (`scope_type` / `scope_id`) | PW2 | E |
| 4 | Group A — option metadata | T1 | — |
| 5 | Category filter bar (`display_in_filter_bar`) | T3 | A |
| 6 | Group B — multi-select and tags | T2, T2b | A, entry-deleted repair, T0c guard for JSON-managed options |
| 7 | Group C — folders | T5 | E, PW2, entry-deleted repair |
| 8 | Group D — image pipeline | T6 | entry-deleted repair (independent of A, B, C, E) |

## Change log

| Date | Group | Change | Status | Approved by |
|---|---|---|---|---|
| 2026-11-11 | A | `myshowcase_field_data`: `value_slug`, `parent_field_data_id`, `image`, `description`, `is_enabled`; unique `(field_id, value_id)` and `(field_id, value_slug)` after backfill; index `(field_id, parent_field_data_id)` | Approved — not implemented | Uriel |
| 2026-11-11 | A | `myshowcase_fields`: `display_option_image`, `display_in_filter_bar` | Approved — not implemented | Uriel |
| 2026-11-11 | B | New table `myshowcase_field_values` | Implemented (`TABLES_DATA`; `FieldValuesRepository`) | Uriel |
| 2026-11-11 | B | `myshowcase_fields`: `enable_option_create`, `allowed_groups_create`; multiple values reuse the existing `allow_multiple_values` | Approved — not implemented | Uriel |
| 2026-11-11 | B | `myshowcase_field_data`: `status` | Approved — not implemented | Uriel |
| 2026-11-11 | B | `myshowcase_field_data`: `user_id` | Approved — not implemented | Uriel |
| 2026-11-11 | C | New tables `myshowcase_folders`, `myshowcase_folder_entries` | Approved — not implemented | Uriel |
| 2026-11-11 | C | `myshowcase_config`: `folders_enabled`, `folders_label_singular`, `folders_label_plural`, `folders_max_depth`, `folders_multiple_membership`, `folders_max_per_user` | Approved — not implemented | Uriel |
| 2026-11-11 | C | `myshowcase_permissions`: `folders_can_create`, `folders_can_manage`, `folders_can_add_others_entries` | Approved — not implemented | Uriel |
| 2026-11-11 | C | `myshowcase_access_logs`: `scope_type`, `scope_id`, index `(scope_type, scope_id, user_id)` | Approved — not implemented | Uriel |
| 2026-11-11 | D | New table `myshowcase_attachment_variants` | Approved — not implemented | Uriel |
| 2026-11-11 | D | `myshowcase_config`: `attachments_medium_width`, `attachments_medium_height`, `attachments_strip_metadata`, `attachments_watermark_enable`, `attachments_watermark_opacity`; widen `attachments_thumbnails_width` and `attachments_thumbnails_height` to SMALLINT UNSIGNED; position stays `attachments_watermark_location` | Approved — not implemented | Uriel |
| 2026-11-11 | D | `myshowcase_config`: widen `attachments_watermark_file` to VARCHAR(255) | Approved — not implemented | Uriel |
| 2026-11-11 | D | `myshowcase_permissions`: `attachments_can_download_original` | Approved — not implemented | Uriel |
| 2026-11-11 | E | `myshowcase_config.password` is wide enough for a `password_hash()` value (already VARCHAR(255)) | Already satisfied by the existing schema | Uriel |
| 2026-11-11 | E | Hash existing plain-text `myshowcase_config.password` values on activation | Approved — not implemented | Uriel |
| 2026-11-11 | E | `myshowcase_access_logs`: `password_fingerprint`, `session_id` | Approved — not implemented | Uriel |
| 2026-11-11 | A–D | S1 naming: `slug` → `value_slug`, `parent_id` → `parent_field_data_id`, `is_active` → `is_enabled`, `created_by` → `user_id` (field data); `option_image_display` → `display_option_image`, `filter_display` → `display_in_filter_bar`, `creatable` → `enable_option_create`, `creatable_groups` → `allowed_groups_create VARCHAR(120)` (fields); `slug` → `folder_slug`, `parent_id` → `parent_folder_id` (folders); `can_create_folders` → `folders_can_create`, `can_manage_folders` → `folders_can_manage`, `can_add_others_entries` → `folders_can_add_others_entries`, `can_download_original` → `attachments_can_download_original` (permissions); `image_medium_width/height` → `attachments_medium_width/height`, `image_strip_metadata` → `attachments_strip_metadata`, `image_watermark` → `attachments_watermark_enable`, `image_watermark_opacity` → `attachments_watermark_opacity` (config); timestamps are `dateline` / `update_dateline`, authors `user_id` | Approved — not implemented | Uriel |
| 2026-11-11 | B, D, E | S2 reuse: multi-select uses `allow_multiple_values` (no `allow_multiple`); `password` already VARCHAR(255); widen `attachments_thumbnails_width/height` to SMALLINT UNSIGNED (no `image_thumb_*`); widen `attachments_watermark_file` to VARCHAR(255) (no `image_watermark_file`); keep `attachments_watermark_location` (no `image_watermark_position`) | Approved — not implemented | Uriel |
| 2026-11-11 | B, C, D | S3 keys: no multi-column primary keys; surrogate keys `field_value_id`, `folder_entry_id`, `variant_id` with unique `(showcase_id, entry_id, field_id, field_data_id)`, `(folder_id, entry_id)`, `(attachment_id, variant)`; indexes `(field_id, field_data_id, showcase_id)`, `entry_id`, `status` | Approved — not implemented | Uriel |
| 2026-11-11 | B | S4: the `myshowcase_field_values` unique key includes `showcase_id` (entry ids are unique only per showcase) | Approved — not implemented | Uriel |
| 2026-11-11 | B | S5: `myshowcase_field_data.status` uses `ContentStatuses` (`0` awaiting approval, `1` visible, `2` soft deleted); rejected tags are soft deleted and purged by a new task in T2b | Approved — not implemented | Uriel |
| 2026-11-11 | A, B, C, D | S6 JSON: options reference their parent through the new key `parent_value_id` (T1), `parent_field_data_id` is never exported; `allowed_groups_create` joins `JsonSchema::GROUP_COLUMNS`; excluded: `myshowcase_field_data.status`, `myshowcase_field_data.user_id`, `attachments_watermark_file`, counter and runtime columns such as `myshowcase_folders.entry_count` | Approved — not implemented | Uriel |
| 2026-11-11 | B, D | Approvals: `myshowcase_field_data.user_id` (formerly `created_by`); the watermark file, carried out as widening `attachments_watermark_file` (formerly `image_watermark_file`) | Approved — not implemented | Uriel |
| 2026-11-12 | Other | `myshowcase_config`: `main_prune_age` SMALLINT UNSIGNED NOT NULL DEFAULT 0 (days since `dateline`; `0` = off), Main tab, used by the pruning task | Implemented | Uriel |
