# Service layer — releases

## Releases on attachments

A **release** is a versioned publish unit (`myshowcase_releases`) tied to one entry. The patch binaries are normal
`myshowcase_attachments` rows with `release_id` set. Attachment handling (attachtypes, quotas, moderation) stays
unchanged: `ReleasesManager::createForEntry` uploads through `AttachmentsManager::uploadAttachment`, then writes
release metadata (`target_field_id`, `target_value_id`, `file_hash`, `output_sha1`, `output_size`, `output_file_name`)
on the attachment row. Non-release attachments keep `release_id = 0` and behave as before.

## `read_only` write path

Entry custom fields marked `read_only` cannot be posted from the form (`EntriesController` strips them;
`EntriesManager::validateEntry` skips them). The **only** writer of release-related caches is
`ReleasesManager::syncEntryCaches` and download-driven updates via `incrementReleaseDownloads`, both calling
`EntriesRepository::updateEntry` with `extra_data` set for keys such as `current_version`, `latest_release_at`,
`patch_files`, and `downloads_total`. Do not relax form-path `read_only` checks elsewhere.

## Feature-flag gating

Flags live in `myshowcase_collections.feature_flags` (JSON). Missing keys are false.

| Flag | Effect |
|------|--------|
| `releases_enabled` | All `ReleasesManager` state changes; off ⇒ clear server-side rejection. |
| `releases_allow_drafts` | `is_draft = 1` on create rejected when false. |
| `releases_allow_archived` | `unarchive` rejected when false. |
| `releases_track_downloads` | When true, release and entry download caches increment on attachment download. |
| `releases_require_output_sha1` | Empty `output_sha1` on a release file rejected when true. |

## Download counts

On attachment download (non-owner, non-thumbnail), `myshowcase_attachments.downloads` always increments. When
`release_id > 0` and `releases_track_downloads` is true, `myshowcase_releases.downloads` and the entry
`downloads_total` read-only field are updated via `ReleasesManager::incrementReleaseDownloads`. When the flag is
false, only the attachment counter changes.

## JSON importer — `metadata` and `feature_flags`

Collection JSON (`type: "collection"`) may include `feature_flags`: exactly five boolean keys
(`releases_enabled`, `releases_allow_drafts`, `releases_allow_archived`, `releases_track_downloads`,
`releases_require_output_sha1`). Unknown keys inside `feature_flags` are rejected. Missing keys default to `false`
on apply; export includes all five keys.

Select, radio, and checkbox field options may include `metadata`: a free-form JSON object (for example base-ROM
checksum fields or emulator platform lists). Unknown keys inside `metadata` are allowed. The sync stores
`metadata` as JSON-encoded text in `myshowcase_field_data.metadata` and exports it as an object again.

## Render: Versions tab and default download

When `FeatureFlags::releasesEnabled()` is true for the showcase’s collection, the entry view
(`pageViewEntry.twig`) includes a **Versions** block (`pageViewEntryReleases.twig`) built by
`RenderManager::buildReleasesView`. Releases are loaded newest first via `ReleasesRepository::listForEntry` with
`includeDrafts = false` and `includeArchived` from `releases_allow_archived`. Each row lists version, published
date, escaped changelog text, and per-file download links from `getFilesForRelease` (attachment download routes).
When there are no visible releases, or when `releases_enabled` is false, neither the Versions block nor the
**Download latest version** strip is shown.

The default download strip (approach **a**) links to the newest release’s first file and shows the version label;
`current_version` on cards continues to use the generic field renderer when `display_in_main_page` is set.

## `select2_users` multi-value storage (D4)

`MultipleChoiceUtil::isMultiple()` treats `select2_users` like `select`: multi-value only when `allow_multiple_values = 1`.

| Mode | Write path | Read path |
|------|------------|-----------|
| Single (`allow_multiple_values = 0`) | User id in the entry scalar column; no `myshowcase_field_values` rows | Scalar column; `SelectUsersField::valuesBuild()` resolves the id to a username |
| Multi (`allow_multiple_values = 1`) | One `myshowcase_field_values` row per user id (`value_id` = `users.uid`); scalar column empty | `EntriesRepository::withMultipleValues()` LEFT JOINs `field_data` (no row for user ids); sort uses `value_id` and `display_order` |

Option-based multi fields (`select`, `checkbox`) store **field_data** option ids. User-based multi fields store **user ids**
and tolerate a missing `field_data` join on read. Validation for multi `select2_users` is in
`EntriesManager::validateSelect2UsersMultiple()` (existence check via `get_user()`, no duplicate ids).