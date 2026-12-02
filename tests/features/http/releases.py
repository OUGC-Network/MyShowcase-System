"""Release service probes against the scratch board (feature flags, drafts, output_sha1)."""
import json
import os
import re
import subprocess
HERE = os.path.dirname(os.path.abspath(__file__))
FLAG_KEYS = [
    'releases_enabled',
    'releases_allow_drafts',
    'releases_allow_archived',
    'releases_track_downloads',
    'releases_require_output_sha1',
]


def _fix(*args):
    board = os.environ.get('MYSHOWCASE_BOARD_ROOT', '')
    if not board:
        raise RuntimeError('MYSHOWCASE_BOARD_ROOT not set by features.configure')
    r = subprocess.run(
        ['php', os.path.join(HERE, 'fixture.php')] + [str(a) for a in args],
        cwd=board,
        capture_output=True,
        text=True,
    )
    lines = [l for l in r.stdout.splitlines() if l.strip()]
    if r.returncode or not lines:
        raise RuntimeError(f'fixture {args[0]} failed: {r.stdout[-500:]} {r.stderr[-300:]}')
    return json.loads(lines[-1])


def _flags_from_db(one, collection_id):
    raw = one(f"select feature_flags from mybb_myshowcase_collections where collection_id={collection_id}") or '{}'
    try:
        decoded = json.loads(raw)
    except json.JSONDecodeError:
        decoded = {}
    return {k: bool(decoded.get(k)) for k in FLAG_KEYS}


def _acp_post_collection_flags(collection_id, checked):
    """POST the real ACP collection edit form via the board-context HTTP client (fixture.php)."""
    wanted = {k: bool(checked.get(k)) for k in FLAG_KEYS}
    return _fix('acp-collection-flags-post', collection_id, json.dumps(wanted))


def run(ok, q, one, sid, media_dir, board_url=None, acp=None):
    """Called from features.run after setup when a gallery entry exists."""
    route = 'gallery'
    col = int(one(f'select collection_id from mybb_myshowcase_config where route_identifier="{route}"') or 0)
    if not col:
        ok(False, 'releases: gallery collection id missing')
        return
    entry_id = int(one(f'select entry_id from mybb_myshowcase_data{sid(route)} order by entry_id asc limit 1') or 0)
    if not entry_id:
        ok(False, 'releases: no gallery entry for probe')
        return

    sample = os.path.join(media_dir, 'photo.jpg')

    _fix('collection-feature-flags', col, '{"releases_enabled":false}')
    off = _fix('release-create-probe', route, entry_id, '0.1.0', 0, 'a' * 40, 'reject', sample)
    ok(off.get('matched') is True, 'release create rejected when releases_enabled is false')

    flags_on = '{"releases_enabled":true,"releases_allow_drafts":false,"releases_require_output_sha1":true,"releases_track_downloads":true}'
    _fix('collection-feature-flags', col, flags_on)

    no_sha = _fix('release-create-probe', route, entry_id, '0.1.1', 0, '', 'reject', sample)
    ok(no_sha.get('matched') is True, 'release create rejected when output_sha1 required and empty')

    draft = _fix('release-create-probe', route, entry_id, '0.1.2', 1, 'b' * 40, 'reject', sample)
    ok(draft.get('matched') is True, 'draft release rejected when releases_allow_drafts is false')

    flags_drafts = '{"releases_enabled":true,"releases_allow_drafts":true,"releases_require_output_sha1":false,"releases_track_downloads":false}'
    _fix('collection-feature-flags', col, flags_drafts)

    ok_create = _fix('release-create-probe', route, entry_id, '1.0.0', 0, '', 'success', sample)
    result = ok_create.get('result') or {}
    diag = (
        f"message={result.get('message', '')!r} class={result.get('class', '')!r} "
        f"file={result.get('file', '')!r} line={result.get('line', '')!r} "
        f"trace={result.get('trace_frames', [])!r} full={result!r}"
    )
    ok(ok_create.get('matched') is True, 'release create succeeds when enabled and output_sha1 not required: ' + diag)
    release_id = int((ok_create.get('result') or {}).get('release_id') or 0)
    ok(release_id > 0, 'release row created')
    attach_release = int(one(f"select count(*) from mybb_myshowcase_attachments where release_id='{release_id}'") or 0)
    ok(attach_release >= 1, 'release attachment row linked by release_id')
    if release_id <= 0:
        return
    attach_id = int(one(f"select attachment_id from mybb_myshowcase_attachments where release_id='{release_id}' limit 1") or 0)
    if attach_id:
        off_track = _fix('release-download-probe', attach_id, 0)
        ok(off_track.get('incremented') is True, 'release downloads unchanged when releases_track_downloads is false')
        on_track = _fix('release-download-probe', attach_id, 1)
        ok(on_track.get('incremented') is True, 'release downloads increment when releases_track_downloads is true')

    render = _fix('acp-collection-edit-render', col)
    ok(render.get('status') == 200, 'ACP collection edit page renders over HTTP')
    checks = render.get('checkboxes') or {}
    ok(all(checks.get(k) for k in FLAG_KEYS), 'ACP collection edit shows all five feature_flag checkboxes')

    _acp_post_collection_flags(col, {k: True for k in FLAG_KEYS})
    flags_all = _flags_from_db(one, col)
    ok(all(flags_all[k] for k in FLAG_KEYS), 'ACP POST saves all five feature flags true')
    _acp_post_collection_flags(
        col,
        {
            'releases_enabled': True,
            'releases_allow_drafts': True,
            'releases_allow_archived': False,
            'releases_track_downloads': False,
            'releases_require_output_sha1': False,
        },
    )
    flags_partial = _flags_from_db(one, col)
    ok(
        flags_partial.get('releases_enabled')
        and flags_partial.get('releases_allow_drafts')
        and not flags_partial.get('releases_allow_archived')
        and not flags_partial.get('releases_track_downloads')
        and not flags_partial.get('releases_require_output_sha1'),
        'ACP POST saves two feature flags false and three true',
    )

    if board_url:
        from front import Front

        guest = Front(board_url)
        public_id = one(
            f'select public_id from mybb_myshowcase_data{sid(route)} where entry_id={entry_id}'
        )
        slug = one(
            f"select entry_slug_custom from mybb_myshowcase_data{sid(route)} where entry_id={entry_id}"
        ) or 'x'
        page = guest.get(f'/showcase.php/{route}/view/{public_id}/{slug}')
        body = page.get('body', '')
        ok('entry-releases' in body, 'entry view shows versions section when releases enabled')
        ok('entry-releases__download' in body, 'entry view shows default download when releases enabled')
        ok('1.0.0' in body, 'entry view shows newest release version near download')

    table = f'mybb_myshowcase_data{sid(route)}'
    cols = {c[1] for c in q(f"pragma table_info('{table}')")}
    if 'current_version' in cols:
        cached_version = one(f"select current_version from {table} where entry_id={entry_id}")
        ok(cached_version == '1.0.0', 'current_version cache is set on the entry after release create')
        card = _fix('entry-card-probe', route)
        ok(card.get('status') == 200, 'main list page renders for card probe')
        card_body = card.get('body') or ''
        ok('1.0.0' in card_body, 'main list card shows current_version after release create')
    else:
        ok(True, 'card probe skipped: gallery data table has no current_version field (requires rom_hacks collection)')

    _fix('collection-feature-flags', col, '{"releases_enabled":false}')
    if board_url:
        from front import Front

        guest = Front(board_url)
        public_id = one(
            f'select public_id from mybb_myshowcase_data{sid(route)} where entry_id={entry_id}'
        )
        slug = one(
            f"select entry_slug_custom from mybb_myshowcase_data{sid(route)} where entry_id={entry_id}"
        ) or 'x'
        page = guest.get(f'/showcase.php/{route}/view/{public_id}/{slug}')
        body = page.get('body', '')
        ok('entry-releases' not in body, 'entry view hides versions when releases disabled')
        ok('entry-releases__download' not in body, 'entry view hides download block when releases disabled')