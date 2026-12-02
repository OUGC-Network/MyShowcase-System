#!/usr/bin/env python3
"""Build imports/JSON/collections/rom_hacks.json and tests/fixtures/rom-hacks/ids.json.

Run from anywhere: python3 tests/rom-hacks/build_collection_json.py
"""
import json
import os

REPO = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
COLLECTION_OUT = os.path.join(
    REPO, 'Upload', 'inc', 'plugins', 'myshowcase', 'imports', 'JSON', 'collections', 'rom_hacks.json'
)
IDS_OUT = os.path.join(REPO, 'tests', 'fixtures', 'rom-hacks', 'ids.json')

# slug, label, platform, game_code, region, revision
BASE_ROM = [
    ("poke_red", "Pokémon Red", "gb", "", "USA", 0),
    ("poke_blue", "Pokémon Blue", "gb", "", "USA", 0),
    ("poke_red_france", "Pokémon Rouge (France)", "gb", "", "France", 0),
    ("poke_blue_france", "Pokémon Bleue (France)", "gb", "", "France", 0),
    ("poke_yellow", "Pokémon Yellow", "gb", "", "USA", 0),
    ("poke_gold", "Pokémon Gold", "gbc", "", "USA", 0),
    ("poke_silver", "Pokémon Silver", "gbc", "", "USA", 0),
    ("poke_crystal", "Pokémon Crystal", "gbc", "", "USA", 0),
    ("poke_crystal_rev1", "Pokémon Crystal (Rev 1)", "gbc", "", "USA", 1),
    ("poke_tcg", "Pokémon Trading Card Game", "gbc", "", "USA", 0),
    ("poke_ruby", "Pokémon Ruby", "gba", "AXVE", "USA", 0),
    ("poke_ruby_rev2", "Pokémon Ruby (Rev 2)", "gba", "AXVE", "USA", 2),
    ("poke_sapphire", "Pokémon Sapphire", "gba", "AXPE", "USA", 0),
    ("poke_sapphire_rev1", "Pokémon Sapphire (Rev 1)", "gba", "AXPE", "USA", 1),
    ("poke_sapphire_rev2", "Pokémon Sapphire (Rev 2)", "gba", "AXPE", "USA", 2),
    ("poke_emerald", "Pokémon Emerald", "gba", "BPEE", "USA", 0),
    ("poke_firered", "Pokémon FireRed", "gba", "BPRE", "USA", 0),
    ("poke_firered_rev1", "Pokémon FireRed (Rev 1)", "gba", "BPRE", "USA", 1),
    ("poke_leafgreen", "Pokémon LeafGreen", "gba", "BPGE", "USA", 0),
    ("poke_leafgreen_rev1", "Pokémon LeafGreen (Rev 1)", "gba", "BPGE", "USA", 1),
    ("poke_pinball_rs", "Pokémon Pinball: Ruby & Sapphire", "gba", "BPPE", "USA", 0),
    ("poke_md_rrt", "Pokémon Mystery Dungeon: Red Rescue Team", "gba", "B24E", "USA", 0),
    ("poke_diamond_rev5", "Pokémon Diamond (Rev 5)", "nds", "ADAE", "USA", 5),
    ("poke_pearl_rev5", "Pokémon Pearl (Rev 5)", "nds", "APAE", "USA", 5),
    ("poke_diamond_rev5_de", "Pokémon Diamant (Rev 5, Germany)", "nds", "ADAD", "Germany", 5),
    ("poke_pearl_rev5_de", "Pokémon Perl (Rev 5, Germany)", "nds", "APAD", "Germany", 5),
    ("poke_platinum", "Pokémon Platinum", "nds", "CPUE", "USA", 1),
    ("poke_platinum_rev0", "Pokémon Platinum (Rev 0)", "nds", "CPUE", "USA", 0),
    ("poke_heartgold", "Pokémon HeartGold", "nds", "IPKE", "USA", 0),
    ("poke_soulsilver", "Pokémon SoulSilver", "nds", "IPGE", "USA", 0),
    ("poke_black", "Pokémon Black", "nds", "IRBO", "USA", 0),
    ("poke_white", "Pokémon White", "nds", "IRAO", "USA", 0),
    ("poke_black_2", "Pokémon Black 2", "nds", "IREO", "USA", 0),
    ("poke_white_2", "Pokémon White 2", "nds", "IRDO", "USA", 0),
    ("poke_md_eos", "Pokémon Mystery Dungeon: Explorers of Sky", "nds", "C2SE", "USA", 0),
    ("poke_conquest", "Pokémon Conquest", "nds", "", "USA", 0),
]

# slug, label, platforms, systems
EMULATORS = [
    ("mgba", "mGBA", ["gb", "gbc", "gba"], ["desktop"]),
    ("retroarch", "RetroArch", ["gb", "gbc", "gba", "nds"], ["desktop", "android", "ios"]),
    ("pizza_boy", "Pizza Boy", ["gba", "gb", "gbc"], ["android"]),
    ("lemuroid", "Lemuroid", ["gb", "gbc", "gba", "nds"], ["android"]),
    ("delta", "Delta", ["gb", "gbc", "gba", "nds"], ["ios"]),
    ("manic_emu", "Manic EMU", ["gb", "gbc", "gba", "nds"], ["ios"]),
    ("melonds", "melonDS", ["nds"], ["desktop", "android"]),
    ("desmume", "DeSmuME", ["nds"], ["desktop"]),
    ("sameboy", "SameBoy", ["gb", "gbc"], ["desktop"]),
    ("bgb", "BGB", ["gb", "gbc"], ["desktop"]),
    ("vba", "VisualBoyAdvance", ["gb", "gbc", "gba"], ["desktop"]),
    ("gpsp", "gpSP", ["gba"], ["desktop", "android"]),
    ("real_hardware", "Real hardware / flash cart", ["gb", "gbc", "gba", "nds"], ["hardware"]),
]

TAG_FIELDS = [
    ("tags_category", "Category tags", [
        "traditional", "non_traditional", "story", "demake", "roguelite", "puzzle",
        "minigame", "escape_room", "technical_concept",
    ]),
    ("tags_altered", "Altered tags", [
        "additional_story", "day_night_cycle", "double_battles", "fairy_type", "gigantamax",
        "megas", "move_changes", "pss", "stat_changes", "tera", "translation",
        "type_changes", "type_chart_changes", "z_moves",
    ]),
    ("tags_new", "New content tags", [
        "custom_abilities", "custom_battle_gimmick", "custom_moves", "custom_types",
        "new_items", "new_mechanics", "new_music", "new_region",
    ]),
    ("tags_difficulty", "Difficulty tags", [
        "difficulty_options", "easy", "hard", "kaizo_difficulty", "level_caps_mandatory",
        "level_caps_optional", "level_scaling", "nuzlocke_mode", "rare_candies",
        "vanilla_plus_difficulty", "vanilla_plus_plus_difficulty",
    ]),
    ("tags_gameplay", "Gameplay tags", [
        "demo", "multiplayer_compatibility", "open_world", "post_game_content", "quests",
        "vanilla", "vanilla_multiplayer_compatibility",
    ]),
    ("tags_pokedex", "Pokédex tags", [
        "lt_100_dex_size", "100_300_dex_size", "300_500_dex_size", "500_700_dex_size",
        "700_plus_dex_size", "betamon", "custom_dex", "custom_megas", "custom_regionals",
        "fakemon", "fusions", "gen_1_natdex", "gen_2_natdex", "gen_3_natdex", "gen_4_natdex",
        "gen_5_natdex", "gen_6_natdex", "gen_7_natdex", "gen_8_natdex", "gen_9_natdex",
        "new_forms", "some_fakemon", "vanilla_dex",
    ]),
    ("tags_qol", "QoL tags", [
        "bug_fixes", "built_in_cheats", "built_in_randomizer", "clarified_natures",
        "decapitalization", "dexnav", "easy_evs_ivs_dvs", "easy_exp", "following_pokemon",
        "hm_improvements", "reusable_tms", "revised_trade_evos", "running_shoes",
        "tons_of_qol", "visible_ivs_evs_dvs", "wonder_trade",
    ]),
    ("tags_tone", "Tone tags", ["comedy", "exploration", "lighthearted", "mature", "profanity"]),
    ("tags_engine", "Engine tags", ["cfru", "hg_engine", "pokeemerald_expansion"]),
]

LANGUAGES = [
    "English", "Spanish", "French", "German", "Italian", "Portuguese",
    "Japanese", "Korean", "Chinese", "Russian", "Polish", "Other",
]

AI_FIELDS = [
    ("ai_graphics", "AI graphics"),
    ("ai_music", "AI music"),
    ("ai_story", "AI story"),
    ("ai_translation", "AI translation"),
    ("ai_events", "AI events"),
    ("ai_code", "AI code"),
]

AI_LEVELS = ["None", "A little", "Some", "Most", "All"]


def option(value_id, value, order, metadata=None):
    row = {"value_id": int(value_id), "value": value, "display_order": int(order)}
    if metadata is not None:
        row["metadata"] = metadata
    return row


def labeled(items):
    return [option(i + 1, label, i + 1) for i, label in enumerate(items)]


def field(order, key, label, html_type, field_type, **extra):
    row = {
        "field_key": key,
        "label": label,
        "html_type": html_type,
        "field_type": field_type,
        "display_order": order,
        "render_order": order,
        "is_enabled": 1,
        "allowed_groups_fill": "all",
        "allowed_groups_view": "all",
    }
    row.update(extra)
    return row


def base_rom_options():
    options = []
    for index, (slug, name, platform, game_code, region, revision) in enumerate(BASE_ROM, start=1):
        options.append(option(index, name, index, {
            "rom_slug": slug,
            "platform": platform,
            "game_code": game_code,
            "region": region,
            "revision": revision,
            "file_size": 0,
            "crc32": "",
            "md5": "",
            "sha1": "",
        }))
    return options


def emulator_options():
    options = []
    for index, (slug, name, platforms, systems) in enumerate(EMULATORS, start=1):
        options.append(option(index, name, index, {
            "emulator_slug": slug,
            "platforms": list(platforms),
            "systems": list(systems),
        }))
    return options


def build_fields():
    fields = [
        field(1, "summary", "Summary", "text", "varchar",
              description="One line shown on the hack card, under the title.",
              enable_description=1, enable_search=1, is_required=1,
              minimum_length=10, maximum_length=160),
        field(2, "base_rom", "Base ROM", "select", "varchar",
              description="The clean ROM players need to apply your patch.",
              maximum_length=40, is_required=1, enable_search=1,
              options=base_rom_options()),
        field(3, "completion_status", "Completion", "select", "varchar",
              maximum_length=10, is_required=1, enable_search=1,
              options=labeled(["complete", "beta", "alpha", "demo"])),
        field(4, "is_archived", "Archived", "checkbox", "text",
              description="The hack is no longer updated.",
              options=[option(1, "No longer updated", 1)]),
        field(5, "playtime", "Playtime", "select", "varchar",
              maximum_length=10, enable_search=1,
              options=labeled(["<1 hour", "1-2 hrs", "2-4 hrs", "4-8 hrs", "8+ hrs", "30+ hrs"])),
        field(6, "graphics", "Graphics", "select", "varchar",
              maximum_length=10, enable_search=1,
              options=labeled(["New Graphics", "Vanilla Graphics"])),
    ]

    order = 7
    for key, label, slugs in TAG_FIELDS:
        fields.append(field(
            order, key, label, "select", "text",
            maximum_length=500, allow_multiple_values=1, enable_search=1,
            options=labeled(slugs),
        ))
        order += 1

    fields.append(field(
        order, "languages", "Languages", "select", "text",
        maximum_length=120, allow_multiple_values=1, enable_search=1,
        options=labeled(LANGUAGES),
    ))
    order += 1

    fields.append(field(
        order, "screenshots", "Screenshots", "file", "text",
        allow_multiple_values=1, maximum_length=500, maximum_size=10240,
        file_types="png,jpg,jpeg,gif,webp",
        description="The first image is the cover on hack cards.",
        display_in_main_page=1,
    ))
    order += 1

    fields.append(field(
        order, "patch_files", "Patch files", "file", "text",
        allow_multiple_values=1, maximum_length=500, maximum_size=51200,
        file_types="bps,ips,ups,xdelta,ppf", read_only=1,
        display_in_create_update_page=0, display_in_view_page=0, display_in_main_page=0,
        description="Written by the releases feature only. ROM files (.gb, .gbc, .gba, .nds) are never accepted.",
    ))
    order += 1

    fields.append(field(
        order, "recommended_emulators", "Recommended emulators", "select", "text",
        maximum_length=250, allow_multiple_values=1, display_in_main_page=0,
        options=emulator_options(),
    ))
    order += 1

    fields.append(field(
        order, "unsupported_emulators", "Unsupported emulators", "select", "text",
        maximum_length=250, allow_multiple_values=1, display_in_main_page=0,
        options=emulator_options(),
    ))
    order += 1

    ai_options = [option(level, label, level) for level, label in enumerate(AI_LEVELS)]
    for key, label in AI_FIELDS:
        fields.append(field(
            order, key, label, "select", "tinyint",
            is_required=0, default_value="0", display_in_main_page=0,
            options=ai_options,
        ))
        order += 1

    fields.extend([
        field(order, "ai_note", "AI note", "textarea", "text",
              maximum_length=2000, display_in_main_page=0,
              parser_enable=1, parser_allow_mycode=1),
        field(order + 1, "team_name", "Team name", "text", "varchar",
              maximum_length=120, enable_search=1,
              description="Shown as the author when it differs from your username."),
        field(order + 2, "contributors", "Contributors", "select2_users", "text",
              maximum_length=250, allow_multiple_values=1, display_in_main_page=0),
        field(order + 3, "credits", "Credits", "textarea", "text",
              maximum_length=20000, display_in_main_page=0,
              parser_enable=1, parser_allow_mycode=1, parser_allow_image_code=0),
        field(order + 4, "link_discord", "Discord", "url", "varchar",
              maximum_length=255, display_in_main_page=0,
              input_pattern=r"https://(discord\.gg|discord\.com)/.+"),
        field(order + 5, "link_website", "Website", "url", "varchar",
              maximum_length=255, display_in_main_page=0),
        field(order + 6, "link_source", "Source", "url", "varchar",
              maximum_length=255, display_in_main_page=0),
        field(order + 7, "link_documentation", "Documentation", "url", "varchar",
              maximum_length=255, display_in_main_page=0),
        field(order + 8, "link_thread", "Thread", "url", "varchar",
              maximum_length=255, display_in_main_page=0),
        field(order + 9, "link_video", "Video", "url", "varchar",
              maximum_length=255, display_in_main_page=0),
        field(order + 10, "is_curated", "Staff pick", "checkbox", "text",
              display_in_main_page=1,
              options=[option(1, "Staff pick", 1)]),
        field(order + 11, "current_version", "Current version", "text", "varchar",
              maximum_length=40, read_only=1,
              display_in_create_update_page=0, display_in_main_page=1),
        field(order + 12, "latest_release_at", "Latest release", "datetime-local", "datetime",
              read_only=1, display_in_create_update_page=0),
        field(order + 13, "downloads_total", "Downloads", "number", "int",
              maximum_length=10, read_only=1, display_in_create_update_page=0),
        field(order + 14, "trending_score", "Trending score", "number", "int",
              maximum_length=10, read_only=1,
              display_in_create_update_page=0, display_in_view_page=0, display_in_main_page=0),
    ])
    return fields


def build_document():
    return {
        "type": "collection",
        "version": "1.0.0",
        "name": "ROM hacks",
        "feature_flags": {
            "releases_enabled": True,
            "releases_allow_drafts": True,
            "releases_allow_archived": True,
            "releases_track_downloads": True,
            "releases_require_output_sha1": False,
        },
        "fields": build_fields(),
    }


def build_ids():
    return {
        "rom_slug": {slug: index for index, (slug, *_) in enumerate(BASE_ROM, start=1)},
        "emulator_slug": {slug: index for index, (slug, *_) in enumerate(EMULATORS, start=1)},
    }


def dump(path, document):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, 'w', encoding='utf-8') as handle:
        json.dump(document, handle, indent=4, ensure_ascii=False)
        handle.write('\n')


def main():
    document = build_document()
    fields = document['fields']
    option_count = sum(len(entry.get('options', [])) for entry in fields)
    if len(fields) != 41:
        raise SystemExit(f'expected 41 fields, got {len(fields)}')
    dump(COLLECTION_OUT, document)
    dump(IDS_OUT, build_ids())
    print(f'fields {len(fields)}')
    print(f'options {option_count}')
    print(COLLECTION_OUT)
    print(IDS_OUT)


if __name__ == '__main__':
    main()
