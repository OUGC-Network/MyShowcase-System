#!/usr/bin/env python3
"""Folder concurrency harness (T5 Batch 1 corrective). One fresh board per scenario, three engines.

    python3 tests/folders/http/concurrency.py --engine sqlite|mysql|pgsql --mybb DIR --scratch DIR [--port N] [--scenario C01]
"""
import argparse
import json
import multiprocessing
import os
import shutil
import subprocess
import sys
import time

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, '..', '..', '..'))
sys.path.insert(0, os.path.join(REPO, 'tests', 'json-sync', 'http'))

import board as harness_board  # noqa: E402

sys.path.insert(0, HERE)
from board_common import activate_with_retry, php_binary, php_cmd  # noqa: E402

SCENARIOS = [f'C{n:02d}' for n in range(1, 11)]
PORTS = {'sqlite': 21000, 'mysql': 21010, 'pgsql': 21020}

WORKER_TIMEOUT = 120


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


def release_board(ctx, scratch_sub: str) -> None:
    """Stop servers, drop remote DBs (mysql/pgsql), then remove the board tree (sqlite file lives here)."""
    try:
        ctx.close()
    finally:
        board_dir = ctx.board
        if os.path.isdir(board_dir):
            shutil.rmtree(board_dir, ignore_errors=True)
        if os.path.isdir(scratch_sub):
            shutil.rmtree(scratch_sub, ignore_errors=True)
        log = os.path.join(scratch_sub, f'php_{ctx.engine}.log')
        if os.path.isfile(log):
            os.remove(log)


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


def _validate_worker_process(worker: int, proc: subprocess.CompletedProcess[str]) -> tuple[dict, str | None]:
    if proc.returncode not in (0, 1):
        return {}, f'worker {worker} exit {proc.returncode}: ' + (proc.stderr or proc.stdout)[-400:]
    try:
        payload = _json_payload(proc.stdout)
    except (json.JSONDecodeError, ValueError) as error:
        body = proc.stdout[-600:] + (proc.stderr[-300:] if proc.stderr else '')
        return {}, f'worker {worker} invalid JSON: {error} {body}'
    if int(payload.get('worker', -9)) != worker:
        return {}, f'worker {worker} id mismatch in payload'
    if payload.get('error'):
        return {}, f'worker {worker} reported error: {payload["error"]}'
    if 'ok' not in payload or 'scenario' not in payload:
        return {}, f'worker {worker} missing outcome fields'
    return payload, None


def run_workers(board_dir: str, scenario: str, state_path: str) -> tuple[list[dict], str | None]:
    args = [(scenario, wid, state_path, board_dir) for wid in (0, 1)]
    with multiprocessing.Pool(2) as pool:
        first = pool.apply_async(_worker, (args[0],))
        second = pool.apply_async(_worker, (args[1],))
        try:
            results = [first.get(timeout=WORKER_TIMEOUT + 30), second.get(timeout=WORKER_TIMEOUT + 30)]
        except multiprocessing.TimeoutError:
            return [], 'worker pool timed out'
    if len(results) != 2:
        return [], f'expected 2 worker results, got {len(results)}'
    outcomes = []
    for worker_id, proc in enumerate(results):
        payload, error = _validate_worker_process(worker_id, proc)
        if error:
            return [], error
        outcomes.append(payload)
    return outcomes, None


def run_scenario(board_dir: str, scenario: str, state_path: str, server_ctx=None) -> tuple[bool, str, list[dict]]:
    if server_ctx is not None and server_ctx.server is not None:
        server_ctx.stop()

    setup = subprocess.run(
        php_cmd(os.path.join(REPO, 'tests', 'folders', 'http', 'fixture.php'), 'concurrency-setup', scenario, state_path),
        cwd=board_dir,
        capture_output=True,
        text=True,
        timeout=WORKER_TIMEOUT,
    )
    if setup.returncode != 0:
        return False, setup.stderr or setup.stdout, []
    try:
        setup_payload = _json_payload(setup.stdout)
    except (json.JSONDecodeError, ValueError):
        return False, 'setup produced invalid JSON', []
    if not setup_payload.get('ok'):
        return False, 'setup reported failure', []

    outcomes, worker_error = run_workers(board_dir, scenario, state_path)
    if worker_error:
        return False, worker_error, outcomes

    if scenario == 'C08':
        with open(state_path, encoding='utf-8') as handle:
            merged = json.load(handle)
        merged['phase_a_workers'] = outcomes
        with open(state_path, 'w', encoding='utf-8') as handle:
            json.dump(merged, handle)
        verify_a = subprocess.run(
            php_cmd(
                os.path.join(REPO, 'tests', 'folders', 'http', 'fixture.php'),
                'concurrency-verify',
                scenario,
                state_path,
                'a',
            ),
            cwd=board_dir,
            capture_output=True,
            text=True,
            timeout=WORKER_TIMEOUT,
        )
        if verify_a.returncode != 0:
            detail = verify_a.stdout.strip() or verify_a.stderr
            return False, f'phase A verify failed: {detail}', outcomes
        setup_b = subprocess.run(
            php_cmd(os.path.join(REPO, 'tests', 'folders', 'http', 'fixture.php'), 'concurrency-setup-b', scenario, state_path),
            cwd=board_dir,
            capture_output=True,
            text=True,
            timeout=WORKER_TIMEOUT,
        )
        if setup_b.returncode != 0:
            return False, setup_b.stderr or setup_b.stdout, outcomes
        outcomes_b, worker_error_b = run_workers(board_dir, scenario, state_path)
        if worker_error_b:
            return False, worker_error_b, outcomes + outcomes_b
        outcomes = outcomes_b

    verify = subprocess.run(
        php_cmd(os.path.join(REPO, 'tests', 'folders', 'http', 'fixture.php'), 'concurrency-verify', scenario, state_path),
        cwd=board_dir,
        capture_output=True,
        text=True,
        timeout=WORKER_TIMEOUT,
    )
    if verify.returncode != 0:
        detail = verify.stdout.strip() or verify.stderr
        return False, detail, outcomes
    try:
        payload = _json_payload(verify.stdout)
    except (json.JSONDecodeError, ValueError):
        return False, 'verify produced invalid JSON', outcomes
    if not payload.get('ok'):
        return False, verify.stdout.strip(), outcomes
    return True, verify.stdout.strip().splitlines()[-1], outcomes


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
    port = a.port or PORTS[a.engine]
    os.makedirs(a.scratch, exist_ok=True)
    scenarios = [a.scenario.upper()] if a.scenario else SCENARIOS
    for scenario in scenarios:
        if scenario not in SCENARIOS:
            sys.exit(f'unknown scenario {scenario}')
    passed = 0
    failed = 0
    for scenario in scenarios:
        sub = os.path.join(a.scratch, scenario.lower())
        os.makedirs(sub, exist_ok=True)
        ctx = harness_board.make_board(a.engine, a.mybb, sub, port + int(scenario[1:]), pl_mode='file')
        try:
            acp = activate_with_retry(harness_board, ctx)
            prepare_showcases(ctx, acp)
            state_path = os.path.join(sub, 'state.json')
            ok, detail, outcomes = run_scenario(ctx.board, scenario, state_path, ctx)
            if ok:
                passed += 1
                print(f'PASS {scenario} ({a.engine}) workers={json.dumps(outcomes)}')
            else:
                failed += 1
                print(f'FAIL {scenario} ({a.engine}) {detail[:500]}')
        except Exception as exc:
            harness_board.discard_board(ctx, sub)
            raise exc
        finally:
            release_board(ctx, sub)
    print(f'{passed} passed, {failed} failed')
    if len(scenarios) < len(SCENARIOS):
        print(f'NOTE: partial run ({len(scenarios)} scenario(s)); not a complete concurrency matrix.')
    sys.exit(1 if failed else 0)


if __name__ == '__main__':
    main()