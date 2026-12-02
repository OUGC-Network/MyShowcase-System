# Releases, feature flags, and option metadata

Schema definitions live in `Upload/inc/plugins/myshowcase/Plugin/Core.php` (`TABLES_DATA`).

## `myshowcase_releases`

| Column | Type | Meaning |
|---|---|---|
| `release_id` | INT, PK, auto-increment | Internal id. |
| `showcase_id` | INT unsigned | Showcase the release belongs to. |
| `entry_id` | INT unsigned | Entry the release belongs to. |
| `version` | VARCHAR | Semantic version string shown in the UI. |
| `changelog` | TEXT, nullable | Plain-text changelog for the release. |
| `published_at` | DATETIME, nullable | When the release was published. |
| `is_draft` | TINYINT | Draft releases (moderation / flag gated). |
| `is_archived` | TINYINT | Archived releases (hidden unless `releases_allow_archived`). |
| `status` | TINYINT | Content status (visible, awaiting, deleted). |
| `downloads` | INT unsigned | Release-level download counter when tracking is enabled. |
| `user_id` | INT unsigned | Author of the release. |
| `dateline` | INT unsigned | Created timestamp. |
| `ipaddress` | BLOB | Packed IP of the creator. |

## Release columns on `myshowcase_attachments`

Release files are normal attachments with `release_id` set. Additional columns:

| Column | Meaning |
|---|---|
| `release_id` | Owning release, or `0` for non-release attachments. |
| `target_field_id` | Field id of the base-ROM (or similar) option the patch targets. |
| `target_value_id` | `value_id` of the target option in `myshowcase_field_data`. |
| `file_hash` | Hash of the uploaded patch file. |
| `output_sha1` | SHA-1 of the patched output when supplied. |
| `output_size` | Size of the patched output in bytes. |
| `output_file_name` | Suggested output filename. |

## `myshowcase_collections.feature_flags`

TEXT column holding a JSON object. Five known keys (all booleans; missing treated as false):

| Key | Meaning |
|---|---|
| `releases_enabled` | Enables releases subsystem and entry Versions UI. |
| `releases_allow_drafts` | Allows draft releases on create. |
| `releases_allow_archived` | Shows archived releases on the entry view. |
| `releases_track_downloads` | Increments release and entry download caches on download. |
| `releases_require_output_sha1` | Requires `output_sha1` on each release file. |

## `myshowcase_field_data.metadata`

TEXT column holding a JSON object for a select/radio/checkbox option. Keys are free-form. Examples:

**Base ROM option**

```json
{
  "platform": "gba",
  "region": "usa",
  "revision": 0,
  "game_code": "AXVE",
  "crc32": "6c067b87",
  "md5": "f272ac0a892525aee7014429e666306",
  "sha1": "8198054e2f5f3bccb9100be8701f2195e67b44d2"
}
```

**Emulator option**

```json
{
  "platforms": ["windows", "linux"],
  "systems": ["gba", "nds"]
}
```

## `myshowcase_field_values.display_order`

SMALLINT unsigned sort order for multi-value `field_values` rows (tag sort). Written when release tag order is
synced; unchanged by the JSON entry importer in this release.