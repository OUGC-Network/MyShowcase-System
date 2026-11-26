#!/usr/bin/env python3
"""Folder concurrency harness (T5 Batch 1 corrective). One fresh board per scenario, three engines.

    python3 tests/folders/http/concurrency.py --engine sqlite|mysql|pgsql --mybb DIR --scratch DIR [--port N] [--scenario C01]
"""
import argparse
import json
import multiprocessing
import os
import secrets
import shutil
import subprocess
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, '..', '..', '..'))
sys.path.insert(0, os.path.join(REPO, 'tests', 'json-sync', 'http'))

import board as harness_board  # noqa: E402

sys.path.insert(0, HERE)
from board_common import activate_with_retry, php_binary, php_cmd  # noqa: E402

SCENARIOS = [f'C{n:02d}' for n in range(1, 11)]
PORTS = {'sqlite': 21000, 'mysql': 21010, 'pgsql': 21020}

WORKER_TIMEOUT = 120
TWO_PHASE = {'C04', 'C08'}


def _realpath_under(path: str, root: str) -> str:
    real = os.path.realpath(path)
    base = os.path.realpath(root)
    if real == base or real.startswith(base + os.sep):
        return real
    raise ValueError(f'refuse to touch path outside scratch: {path} (root {root})')


def _worker(args):
    scenario, worker_id, state_path, board_dir = args
    cmd = php_cmd(
        os.path.join(REPO, 'tests', 'folders', 'http', 'fixture.php'),
        'concurrency-run',
        scenario,
        str(worker_id),
        state_path,
    )
    return subprocess.run(cmd, cwd=board_dir, capture_output=True, text=True, timeout=WORKER_TIMEOUT)


def _json_payload(text: str) -> dict:
    lines = [line.strip() for line in text.splitlines() if line.strip().startswith('{')]
    if not lines:
        raise ValueError('missing JSON payload')
    return json.loads(lines[-1])


def _worker_outcome_path(state_path: str, worker: int) -> str:
    return os.path.join(os.path.dirname(state_path), 'concurrency', f'worker-{worker}.json')


def _load_worker_file(state_path: str, worker: int) -> dict | None:
    path = _worker_outcome_path(state_path, worker)
    if not os.path.isfile(path):
        return None
    try:
        with open(path, encoding='utf-8') as handle:
            data = json.load(handle)
    except (json.JSONDecodeError, OSError):
        return None
    return data if isinstance(data, dict) else None


def prepare_sqlite_board(board_dir: str) -> dict:
    """Set persistent SQLite pragmas without loading MyBB (avoids CLI/server lock interaction)."""
    db_path = os.path.join(board_dir, 'inc', 'board.db')

    if not os.path.isfile(db_path):
        raise FileNotFoundError(db_path)

    script = (
        f'$pdo=new PDO("sqlite:{db_path}",null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);'
        '$pdo->exec("PRAGMA journal_mode=WAL");'
        '$pdo->exec("PRAGMA busy_timeout=60000");'
        '$jm=(string)$pdo->query("PRAGMA journal_mode")->fetchColumn();'
        '$bt=(int)$pdo->query("PRAGMA busy_timeout")->fetchColumn();'
        'echo json_encode(["journal_mode"=>$jm,"busy_timeout_ms"=>$bt]);'
    )
    proc = subprocess.run([php_binary(), '-r', script], capture_output=True, text=True, check=True, timeout=30)
    return json.loads(proc.stdout.strip())


def save_scenario_evidence(scratch_root: str, scenario: str, engine: str, payload: dict) -> str:
    _realpath_under(scratch_root, scratch_root)
    path = os.path.join(scratch_root, f'{scenario.lower()}-{engine}-evidence.json')
    with open(path, 'w', encoding='utf-8') as handle:
        json.dump(payload, handle, indent=2)
    return path


def release_board(ctx, scratch_sub: str, scratch_root: str, *, discarded: bool) -> list[str]:
    """Stop servers, drop remote DBs, remove only paths under scratch_root."""
    problems: list[str] = []

    try:
        ctx.close()
    except Exception as error:
        problems.append(f'ctx.close: {error}')

    if discarded:
        return problems

    board_dir = ctx.board
    try:
        board_real = _realpath_under(board_dir, scratch_root)
        sub_real = _realpath_under(scratch_sub, scratch_root)
    except ValueError as error:
        problems.append(str(error))
        return problems

    if os.path.isdir(board_real):
        shutil.rmtree(board_real)
        if os.path.exists(board_real):
            problems.append(f'board directory still exists: {board_real}')

    if os.path.isdir(sub_real):
        shutil.rmtree(sub_real)
        if os.path.exists(sub_real):
            problems.append(f'scenario directory still exists: {sub_real}')

    log = os.path.join(scratch_sub, f'php_{ctx.engine}.log')
    if os.path.isfile(log):
        try:
            os.remove(log)
        except OSError as error:
            problems.append(f'log remove: {error}')

    return problems


def prepare_showcases(ctx, acp):
    adm = '/admin/index.php?module=myshowcase-json_sync'
    for route, name in (('blog', 'Blog'), ('gallery', 'Gallery')):
        acp.post(adm, {'action': 'run', 'mode': 'create', 'type': 'collection', 'file': f'collections/{route}.json'})
        acp.post(adm, {'action': 'run', 'mode': 'create', 'type': 'showcase', 'file': f'showcases/{route}.json', 'name': name, 'route_identifier': route})
    subprocess.run(
        php_cmd(os.path.join(REPO, 'tests', 'features', 'http', 'fresh_fixture.php'), 'enable', 'blog', 'gallery'),
        cwd=ctx.board,
        check=True,
        capture_output=True,
        text=True,
    )


def _validate_worker_process(
    worker: int,
    proc: subprocess.CompletedProcess[str],
    scenario: str,
    state: dict,
    state_path: str,
) -> tuple[dict, str | None]:
    diag = {
        'worker': worker,
        'exit': proc.returncode,
        'stdout_tail': proc.stdout[-4000:],
        'stderr_tail': proc.stderr[-2000:] if proc.stderr else '',
    }
    if proc.returncode not in (0, 1):
        return diag, f'worker {worker} exit {proc.returncode}: ' + json.dumps(diag)
    try:
        payload = _json_payload(proc.stdout)
    except (json.JSONDecodeError, ValueError) as error:
        return diag, f'worker {worker} invalid JSON: {error} body={json.dumps(diag)}'
    file_payload = _load_worker_file(state_path, worker)
    if file_payload is None:
        return {**diag, 'payload': payload}, f'worker {worker} missing outcome file'
    if file_payload != payload:
        return {**diag, 'payload': payload, 'file_payload': file_payload}, f'worker {worker} stdout disagrees with outcome file'
    if int(payload.get('worker', -9)) != worker:
        return {**diag, 'payload': payload}, f'worker {worker} id mismatch in payload'
    if str(payload.get('scenario', '')).upper() != scenario.upper():
        return {**diag, 'payload': payload}, f'worker {worker} scenario mismatch expected {scenario}'
    expected_phase = str(state.get('phase', 'a'))
    if str(payload.get('phase', '')) != expected_phase:
        return {**diag, 'payload': payload}, f'worker {worker} phase mismatch expected {expected_phase}'
    expected_subcase = str(state.get('subcase', ''))
    if expected_subcase and str(payload.get('subcase', '')) != expected_subcase:
        return {**diag, 'payload': payload}, f'worker {worker} subcase mismatch expected {expected_subcase}'
    if 'ok' not in payload or not isinstance(payload['ok'], bool):
        return {**diag, 'payload': payload}, f'worker {worker} missing boolean ok field'
    technical = str(payload.get('error', '')).strip()
    if proc.returncode == 0 and technical:
        return {**diag, 'payload': payload}, f'worker {worker} exit 0 with technical error: {technical}'
    if proc.returncode == 0 and payload.get('error_class'):
        return {**diag, 'payload': payload}, f'worker {worker} exit 0 with error_class {payload["error_class"]}'
    if proc.returncode == 1 and not technical:
        return {**diag, 'payload': payload}, f'worker {worker} exit 1 without error field (not domain refusal)'
    if technical:
        return {**diag, 'payload': payload}, f'worker {worker} reported error: {technical}'
    return payload, None


def run_workers(
    board_dir: str,
    scenario: str,
    state_path: str,
    state: dict,
) -> tuple[list[dict], list[dict], str | None]:
    args = [(scenario, wid, state_path, board_dir) for wid in (0, 1)]
    with multiprocessing.Pool(2) as pool:
        first = pool.apply_async(_worker, (args[0],))
        second = pool.apply_async(_worker, (args[1],))
        try:
            results = [first.get(timeout=WORKER_TIMEOUT + 30), second.get(timeout=WORKER_TIMEOUT + 30)]
        except multiprocessing.TimeoutError:
            return [], [{'timeout': True}], 'worker pool timed out'
    if len(results) != 2:
        return [], [], f'expected 2 worker results, got {len(results)}'
    outcomes: list[dict] = []
    diagnostics: list[dict] = []
    errors: list[str] = []
    for worker_id, proc in enumerate(results):
        payload, error = _validate_worker_process(worker_id, proc, scenario, state, state_path)
        if isinstance(payload, dict) and payload:
            diagnostics.append(payload if error else {k: payload[k] for k in ('worker', 'ok', 'scenario', 'phase') if k in payload})
        if error:
            errors.append(error)
        else:
            outcomes.append(payload)
    if errors:
        return outcomes, diagnostics, '; '.join(errors)
    return outcomes, diagnostics, None


def _validate_verifier_payload(payload: dict | None, scenario: str) -> str | None:
    if not isinstance(payload, dict):
        return 'verifier missing payload'
    if str(payload.get('scenario', '')).upper() not in (scenario.upper(), ''):
        return f'verifier scenario mismatch {payload.get("scenario")}'
    checks = payload.get('checks')
    if not isinstance(checks, list) or len(checks) == 0:
        return 'verifier missing named checks'
    for entry in checks:
        if not isinstance(entry, dict) or 'check' not in entry or 'pass' not in entry:
            return 'verifier check entry malformed'
        if not isinstance(entry['pass'], bool):
            return f'verifier check {entry.get("check")} pass is not boolean'
        if not entry['pass']:
            return f'verifier check failed: {entry.get("check")}'
    if not payload.get('ok'):
        return 'verifier ok=false'
    return None


def _run_verify(board_dir: str, scenario: str, state_path: str, phase: str = 'full') -> tuple[bool, dict | None, str]:
    verify = subprocess.run(
        php_cmd(os.path.join(REPO, 'tests', 'folders', 'http', 'fixture.php'), 'concurrency-verify', scenario, state_path, phase),
        cwd=board_dir,
        capture_output=True,
        text=True,
        timeout=WORKER_TIMEOUT,
    )
    detail = verify.stdout.strip() or verify.stderr
    if verify.returncode != 0:
        return False, None, detail
    try:
        payload = _json_payload(verify.stdout)
    except (json.JSONDecodeError, ValueError):
        return False, None, 'verify produced invalid JSON'
    validation_error = _validate_verifier_payload(payload, scenario)
    if validation_error:
        return False, payload, validation_error
    return True, payload, detail


def _validate_setup_payload(payload: dict, scenario: str) -> str | None:
    if not payload.get('ok'):
        return 'setup reported failure'
    if str(payload.get('scenario', '')).upper() != scenario.upper():
        return f'setup scenario mismatch {payload.get("scenario")}'
    return None


def run_scenario(board_dir: str, scenario: str, state_path: str, server_ctx=None) -> tuple[bool, str, dict]:
    result: dict = {'workers': [], 'verifier': None, 'diagnostics': []}

    if server_ctx is not None and server_ctx.server is not None:
        server_ctx.stop()

    if os.path.isfile(os.path.join(board_dir, 'inc', 'board.db')):
        prepare_sqlite_board(board_dir)

    setup = subprocess.run(
        php_cmd(os.path.join(REPO, 'tests', 'folders', 'http', 'fixture.php'), 'concurrency-setup', scenario, state_path),
        cwd=board_dir,
        capture_output=True,
        text=True,
        timeout=WORKER_TIMEOUT,
    )
    if setup.returncode != 0:
        return False, setup.stderr or setup.stdout, result
    try:
        setup_payload = _json_payload(setup.stdout)
    except (json.JSONDecodeError, ValueError):
        return False, 'setup produced invalid JSON', result
    setup_error = _validate_setup_payload(setup_payload, scenario)
    if setup_error:
        return False, setup_error, result

    with open(state_path, encoding='utf-8') as handle:
        state = json.load(handle)

    outcomes, diagnostics, worker_error = run_workers(board_dir, scenario, state_path, state)
    result['workers'].extend(outcomes)
    result['diagnostics'].extend(diagnostics)
    if worker_error:
        return False, worker_error, result

    if scenario in TWO_PHASE:
        with open(state_path, encoding='utf-8') as handle:
            merged = json.load(handle)
        key = 'phase_a_workers' if scenario == 'C08' else 'subcase_4a_workers'
        merged[key] = outcomes
        with open(state_path, 'w', encoding='utf-8') as handle:
            json.dump(merged, handle)

        phase = 'a' if scenario == 'C08' else '4a'
        ok_a, payload_a, detail_a = _run_verify(board_dir, scenario, state_path, phase)
        if not ok_a:
            result['verifier'] = payload_a
            return False, f'phase verify failed: {detail_a}', result

        setup_b = subprocess.run(
            php_cmd(os.path.join(REPO, 'tests', 'folders', 'http', 'fixture.php'), 'concurrency-setup-b', scenario, state_path),
            cwd=board_dir,
            capture_output=True,
            text=True,
            timeout=WORKER_TIMEOUT,
        )
        if setup_b.returncode != 0:
            return False, setup_b.stderr or setup_b.stdout, result
        try:
            setup_b_payload = _json_payload(setup_b.stdout)
        except (json.JSONDecodeError, ValueError):
            return False, 'setup-b produced invalid JSON', result
        setup_b_error = _validate_setup_payload(setup_b_payload, scenario)
        if setup_b_error:
            return False, f'setup-b: {setup_b_error}', result

        with open(state_path, encoding='utf-8') as handle:
            state_b = json.load(handle)
        outcomes_b, diagnostics_b, worker_error_b = run_workers(board_dir, scenario, state_path, state_b)
        result['workers'].extend(outcomes_b)
        result['diagnostics'].extend(diagnostics_b)
        if worker_error_b:
            return False, worker_error_b, result

    ok, payload, detail = _run_verify(board_dir, scenario, state_path)
    result['verifier'] = payload
    if not ok:
        return False, detail, result
    return True, json.dumps(payload), result


def _owned_scenario_dir(scratch_root: str, scenario: str) -> str:
    for _ in range(8):
        token = secrets.token_hex(4)
        sub = os.path.join(scratch_root, f'{scenario.lower()}-{token}')
        if not os.path.exists(sub):
            return sub
    raise RuntimeError(f'could not allocate unique scenario directory under {scratch_root}')


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--engine', required=True, choices=['sqlite', 'mysql', 'pgsql'])
    p.add_argument('--mybb', default=os.environ.get('MYBB_SOURCE', ''))
    p.add_argument('--scratch', required=True)
    p.add_argument('--port', type=int, default=0)
    p.add_argument('--scenario', default='', help='Run a single scenario (e.g. C01); default runs C01–C10.')
    a = p.parse_args()
    if not a.mybb or not os.path.isdir(a.mybb):
        sys.exit('give --mybb: a MyBB 1.9 source tree with its vendor/ folder')
    scratch_root = os.path.realpath(a.scratch)
    if os.path.isdir(scratch_root):
        if any(os.scandir(scratch_root)):
            sys.exit(f'refuse non-empty scratch root (caller must use a fresh directory): {scratch_root}')
    else:
        os.makedirs(scratch_root, exist_ok=False)
    port = a.port or PORTS[a.engine]
    scenarios = [a.scenario.upper()] if a.scenario else SCENARIOS
    for scenario in scenarios:
        if scenario not in SCENARIOS:
            sys.exit(f'unknown scenario {scenario}')
    passed = 0
    failed = 0
    for scenario in scenarios:
        sub = _owned_scenario_dir(scratch_root, scenario)
        os.makedirs(sub)
        ctx = harness_board.make_board(a.engine, a.mybb, sub, port + int(scenario[1:]), pl_mode='file')
        discarded = False
        try:
            acp = activate_with_retry(harness_board, ctx)
            prepare_showcases(ctx, acp)
            state_path = os.path.join(sub, 'state.json')
            ok, detail, evidence = run_scenario(ctx.board, scenario, state_path, ctx)
            save_scenario_evidence(scratch_root, scenario, a.engine, {'ok': ok, 'detail': detail, **evidence})
            if ok:
                passed += 1
                print(f'PASS {scenario} ({a.engine}) {detail[:1200]}')
            else:
                failed += 1
                print(f'FAIL {scenario} ({a.engine}) {detail}')
        except Exception as error:
            harness_board.discard_board(ctx, sub)
            discarded = True
            failed += 1
            print(f'FAIL {scenario} ({a.engine}) exception: {error}')
        finally:
            if not discarded:
                problems = release_board(ctx, sub, scratch_root, discarded=False)
                if problems:
                    print(f'WARN cleanup: {"; ".join(problems)}', file=sys.stderr)
                    failed += 1
    print(f'{passed} passed, {failed} failed')
    if len(scenarios) < len(SCENARIOS):
        print(f'NOTE: partial run ({len(scenarios)} scenario(s)); not a complete concurrency matrix.')
    sys.exit(1 if failed else 0)


if __name__ == '__main__':
    main()