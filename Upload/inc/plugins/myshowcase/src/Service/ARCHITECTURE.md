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