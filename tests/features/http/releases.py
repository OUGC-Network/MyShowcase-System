"""Release service probes against the scratch board (feature flags, drafts, output_sha1)."""
import json
import os
import subprocess

HERE = os.path.dirname(os.path.abspath(__file__))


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


def run(ok, q, one, sid, media_dir):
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