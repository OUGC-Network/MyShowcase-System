# ROM hacks showcase

A ROM hacks showcase lists fictional Pokémon-style hacks for discovery and download. Each entry is one hack with a
title (the subject), a long description (the message), taxonomy tags, screenshots, and links. Players never download a
ROM from the board: only patch files (`.bps`, `.ips`, `.ups`, `.xdelta`, `.ppf`) ship with each release. The releases
subsystem (see [schema/releases.md](schema/releases.md)) stores versions, ties each patch to a base-ROM option, and
maintains the read-only caches on the entry.

## Purpose

The shipped collection and showcase are a **reference install** for the releases-on-attachments design: base ROMs as
select options with JSON `metadata`, patch files as release attachments with `target_value_id`, and demo fixtures that
prove import, tag order, and the Versions tab without real hackdex data or copyrighted ROMs.

The showcase description in `showcases/rom_hacks.json` states the product intent: discover hacks, download patches
only, and patch a clean ROM locally (in-browser patching is explicitly out of scope).

## What ships

| Artifact | Role |
|---|---|
| `Upload/inc/plugins/myshowcase/imports/JSON/collections/rom_hacks.json` | Collection **ROM hacks**: 41 fields, 214 options; release `feature_flags` with `releases_require_output_sha1 = false` until No-Intro DAT |
| `Upload/inc/plugins/myshowcase/imports/JSON/showcases/rom_hacks.json` | Showcase config; `main_sort_default_field = "dateline"`; demo route **`roms`** (set at showcase create; router allows only `[a-z0-9]+`, not `rom_hacks`) |
| `tests/rom-hacks/build_collection_json.py` | Regenerates the collection JSON and `tests/fixtures/rom-hacks/ids.json` |
| `tests/fixtures/rom-hacks/entries.xml` | Format 3 entry import: three fictional hacks (Cinder, Hollowlight, Nexus Redux) |
| `tests/fixtures/rom-hacks/releases.json` + `files/` | Release manifest and minimal patch binaries for `seed_releases.php` |
| `tests/fixtures/rom-hacks/ids.json` | Stable `rom_slug` → `value_id` and `emulator_slug` → `value_id` map for fixtures |
| `tests/rom-hacks/run.php` | End-to-end driver: JSON sync, entry import, release seed, HTML/DB assertions |

Import the collection before the showcase, same pattern as [blog.md](blog.md#importing). Re-applying either JSON file is
idempotent.

**Option ids in JSON.** `JsonValidator` requires each option `value_id` to be an **integer**, not a string. Semantic
slugs (`poke_emerald`, `mgba`, …) belong in option `metadata` (`rom_slug`, `emulator_slug`). Entry imports and release
seeds must reference the numeric `value_id` from the collection (or from `ids.json` after running the builder).

### Staff pick security (D14)

The shipped collection JSON sets `is_curated.allowed_groups_fill` to **`"all"`** so ACP JSON sync accepts the file
(JsonValidator D148 allows only `"all"` in collection files).

**After import, operators must restrict who may set staff pick** — typically `allowed_groups_fill = "3,4"` (super
moderators and admins) in the ACP collection field editor for `is_curated`. Until that step runs, **any member who can
edit an entry can mark their own hack as a staff pick**, which is a moderation and trust risk.

Widening `JsonValidator` to accept comma-separated group lists in JSON files remains a documented follow-up (former
D14=A).

## Field map

Forty custom fields on the collection, in `display_order`. The **gate** column names what may write the field in normal
operation (the entry form, the releases pipeline, or import-only metadata).

| field_key | label | html_type | purpose | gate |
|---|---|---|---|---|
| `summary` | Summary | text | One-line card blurb under the title | author |
| `base_rom` | Base ROM | select | Clean ROM the player must own; options carry `metadata` (see below) | author |
| `completion_status` | Completion | select | `complete`, `beta`, `alpha`, or `demo` | author |
| `is_archived` | Archived | checkbox | Hack is no longer updated | author |
| `playtime` | Playtime | select | Expected play length band | author |
| `graphics` | Graphics | select | New vs vanilla graphics | author |
| `tags_category` | Category tags | select | Hack genre (traditional, roguelite, …); multi-value, searchable | author |
| `tags_altered` | Altered tags | select | Vanilla mechanics altered (megas, tera, …); multi-value | author |
| `tags_new` | New content tags | select | New abilities, region, music, …; multi-value | author |
| `tags_difficulty` | Difficulty tags | select | Difficulty and nuzlocke-style flags; multi-value | author |
| `tags_gameplay` | Gameplay tags | select | Open world, multiplayer, quests, …; multi-value | author |
| `tags_pokedex` | Pokédex tags | select | Dex size, fakemon, natdex scope, …; multi-value | author |
| `tags_qol` | QoL tags | select | QoL changes (reusable TMs, following Pokémon, …); multi-value | author |
| `tags_tone` | Tone tags | select | Comedy, mature, profanity, …; multi-value | author |
| `tags_engine` | Engine tags | select | CFRU, HG engine, pokeemerald expansion; multi-value | author |
| `languages` | Languages | select | Supported languages; multi-value | author |
| `screenshots` | Screenshots | file | Images; first image is the card cover. **XML import:** only `http`/`https` URLs on ports 80/443 (`EntriesImporter` / external-file fetcher); local paths are rejected. Demo fixtures use `placehold.co`; production uploads should use the ACP entry UI | author |
| `patch_files` | Patch files | file | Cache of release patch attachment ids; not shown on create/update | releases |
| `recommended_emulators` | Recommended emulators | select | Emulator options with `metadata.emulator_slug`; multi-value | author |
| `unsupported_emulators` | Unsupported emulators | select | Same option set as recommended; multi-value | author |
| `ai_graphics` | AI graphics | select | AI use level 0–4 (None … All) | author |
| `ai_music` | AI music | select | Same 0–4 scale | author |
| `ai_story` | AI story | select | Same 0–4 scale | author |
| `ai_translation` | AI translation | select | Same 0–4 scale | author |
| `ai_events` | AI events | select | Same 0–4 scale | author |
| `ai_code` | AI code | select | Same 0–4 scale | author |
| `ai_note` | AI note | textarea | Free-text AI disclosure | author |
| `team_name` | Team name | text | Display author when it differs from the username | author |
| `contributors` | Contributors | select2_users (multi) | MyBB users linked as contributors | author (multi-user field, task 4) |
| `credits` | Credits | textarea | Credits and thanks (MyCode allowed) | author |
| `link_discord` | Discord | url | Discord invite URL (`input_pattern` on discord hosts) | author |
| `link_website` | Website | url | Project website | author |
| `link_source` | Source | url | Source repository | author |
| `link_documentation` | Documentation | url | External docs | author |
| `link_thread` | Thread | url | Forum thread | author |
| `link_video` | Video | url | Trailer or playthrough | author |
| `is_curated` | Staff pick | checkbox | Curated / staff-pick flag; **shipped** `allowed_groups_fill` is `"all"`; restrict to groups **3,4** in ACP after import (see D14) | author until restricted |
| `current_version` | Current version | text | Newest published release version; card badge | releases |
| `latest_release_at` | Latest release | datetime-local | Timestamp of the newest release | releases |
| `downloads_total` | Downloads | number | Entry-level download total when tracking is on | releases |
| `trending_score` | Trending score | number | Placeholder for future ranking; hidden on main and view | none |

Multi-select tag and language fields use `field_type` `text` with `allow_multiple_values = 1` (decision D184). AI selects
use option `value_id` **0–4** for None through All.

Release-backed fields are `read_only` on the entry form; `ReleasesManager` writes them through the deliberate bypass
described in [schema/releases.md](schema/releases.md) and `Upload/inc/plugins/myshowcase/src/Service/ARCHITECTURE.md`.
`patch_files` accepts only patch extensions via `file_types`; ROM extensions are refused (complements decision D7).

## Base ROM metadata

Each `base_rom` option row may carry a JSON `metadata` object on `myshowcase_field_data.metadata` (decision D2). The
shipped file defines **36** Pokémon cartridge options from Game Boy through NDS. Every option includes at least:

| Key | Meaning |
|---|---|
| `rom_slug` | Stable slug for fixtures and release filenames (e.g. `poke_emerald`) |
| `platform` | `gb`, `gbc`, `gba`, or `nds` |
| `game_code` | Title ID when known (e.g. `BPEE` for Emerald); empty for some titles |
| `region` | Display region (mostly `USA`; some France/Germany rows) |
| `revision` | Integer revision |
| `file_size` | `0` in the demo (checksums not populated) |
| `crc32`, `md5`, `sha1` | Empty strings in the demo |

Release attachments set `target_field_id` to the `base_rom` field and `target_value_id` to the chosen option’s integer
`value_id` (see attachment columns in [schema/releases.md](schema/releases.md)). Fixtures map slugs through
`tests/fixtures/rom-hacks/ids.json` (e.g. `poke_emerald` → `16`, `poke_firered_rev1` → `18`, `poke_heartgold` → `29`).

Checksum population from No-Intro DAT and ROM header sniffing are out of scope (D7).

## Feature flags

The five booleans live on **`myshowcase_collections.feature_flags`** (TEXT JSON), not on the showcase file. Missing keys
are treated as `false`; see the full table in [schema/releases.md](schema/releases.md#myshowcase_collectionsfeature_flags).

The shipped `collections/rom_hacks.json` enables all five flags:

| Key | Shipped | Effect on this showcase |
|---|---|---|
| `releases_enabled` | `true` | Versions tab and release creation |
| `releases_allow_drafts` | `true` | Draft releases allowed |
| `releases_allow_archived` | `true` | Archived releases visible on the entry view |
| `releases_track_downloads` | `true` | Release, attachment, and `downloads_total` counters on patch download |
| `releases_require_output_sha1` | `false` | Shipped off until No-Intro DAT fills base-ROM checksums; ACP may enable it later |

The ACP collection editor round-trips these flags through `FeatureFlags`. The demo driver asserts the shipped defaults,
including `releases_require_output_sha1 = false`.

## Demo fixtures

**Entries** (`tests/fixtures/rom-hacks/entries.xml`): three fictional hacks with integer `value_id`s for every set
field, one **screenshot** per hack via HTTPS `placehold.co` URLs in the XML (see D13 and the `screenshots` row above),
and tag lists ordered for `display_order` checks. Optional offline PNG bytes live under `tests/fixtures/rom-hacks/files/`
for manual use; they are **not** fed through the XML importer. Cinder uses Emerald (`16`); Hollowlight is staff-pick
(`is_curated`); Nexus Redux is archived (`is_archived`). The XML header `route_identifier` is **`roms`**.

**Releases** (`seed_releases.php` + `releases.json`): four releases across the three entries, with two FireRed revision
targets on Hollowlight. Patch bytes are tiny placeholders under `tests/fixtures/rom-hacks/files/`; `output_sha1` values
are deterministic demo hashes from the manifest formula.

**Driver** (`tests/rom-hacks/run.php`): copies plugin `Upload/`, JSON-syncs collection and showcase, runs
`board_fixture.php apply-is-curated-policy` (test-only: sets live `is_curated.allowed_groups_fill` to `3,4` as an
operator would in ACP after import), imports entries, seeds releases, and asserts list cards, cover images, Versions tab
HTML, tag order, and feature flags on SQLite.

**Test-only board helper** (`tests/rom-hacks/board_fixture.php` · `apply-is-curated-policy`): not part of the plugin;
simulates the required post-import ACP step from D14. Do not expose this to production operators.

## Decisions

One-line log for this showcase (task ROM-hacks / releases scope):

| Id | Decision |
|---|---|
| D0 | Base ref `MyShowcase-System@main`; verification on clean `mybb19@origin/dev-1.9`. |
| D1 | Releases unified with attachments: `myshowcase_releases`, seven attachment columns, collection `feature_flags`. |
| D2 | Option `metadata` on `myshowcase_field_data` shipped with JSON import/export. |
| D3 | `display_order` on `myshowcase_field_values` for author tag order on cards. |
| D4 | `select2_users` multi-value support when `allow_multiple_values = 1` (implemented task 4). |
| D5 | Demo seeder and driver under `tests/fixtures/rom-hacks/` and `tests/rom-hacks/`. |
| D6 | Main list default sort field `dateline`. |
| D7 | ROM header sniffing out of scope; extension and attachtypes guard uploads. |
| D8 | Verification on clean board checkout; operator deploy tree not used as source. |
| D9 | Patch-only distribution: no `.gb`/`.gbc`/`.gba`/`.nds` in fixtures; patches only on releases. |
| D10 | Option `value_id` is an **integer** in collection JSON; slugs live in `metadata.rom_slug` / `metadata.emulator_slug`. Fixtures map slugs through `tests/fixtures/rom-hacks/ids.json`. |
| D11 | AI disclosure selects use `is_required: 0` and `default_value: "0"` so `value_id` 0 (None) imports cleanly; authors may leave disclosure unset without blocking entry save. |
| D12 | Superseded by **D14**. Originally: ship `is_curated.allowed_groups_fill = "3,4"` in collection JSON. |
| D13 | Each demo hack ships one cover screenshot; list cards use `thread__image` with board-hosted attachment URLs after import (source URLs are `placehold.co` in XML). |
| D14 | Ship `is_curated.allowed_groups_fill = "all"` in collection JSON; **operators must** set `3,4` via ACP after import. Until then, any user can self-mark staff pick. JsonValidator D148 widening remains follow-up. Demo uses `apply-is-curated-policy`. |

(D4.1 — single-value `select2_users` stays on the scalar column; multi-value uses `field_values` — storage detail of D4.)

## Known follow-ups

- In-browser patcher (apply patch, verify `output_sha1`, save `output_file_name` locally).
- `trending_score` cron and `downloads_total` aggregation beyond release download events.
- `select2_entries` field type (unchanged by this task).
- ACP UI to edit per-option `metadata` (today: import JSON only).
- JsonValidator D148: accept board-local group lists in collection JSON (former D14=A).
- Real hackdex taxonomy, real team names, and No-Intro checksum backfill on base ROM options.
- MySQL and PostgreSQL verification of the demo driver (SQLite only in the shipped runner).