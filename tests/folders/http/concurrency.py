#!/usr/bin/env python3
"""Folder concurrency harness (T5 Batch 1 corrective). One fresh board per scenario, three engines.

    python3 tests/folders/http/concurrency.py --engine sqlite|mysql|pgsql --mybb DIR --scratch DIR [--port N]
"""
import argparse
import json
import multiprocessing
import os
import subprocess
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, '..', '..', '..'))
sys.path.insert(0, os.path.join(REPO, 'tests', 'json-sync', 'http'))

import board as harness_board  # noqa: E402

sys.path.insert(0, HERE)
from board_common import activate_with_retry, php_cmd  # noqa: E402

SCENARIOS = [f'C{n:02d}' for n in range(1, 11)]
# Base ports away from tests/folders/http/board.py defaults to avoid stale php -S listeners.
PORTS = {'sqlite': 21000, 'mysql': 21010, 'pgsql': 21020}

_barrier = None


def _init_barrier(barrier):
    global _barrier
    _barrier = barrier


def _worker(args):
    scenario, worker_id, state_path, board_dir = args
    _barrier.wait()
    cmd = php_cmd(os.path.join(REPO, 'tests', 'folders', 'http', 'fixture.php'), 'concurrency-run', scenario, str(worker_id), state_path)
    return subprocess.run(cmd, cwd=board_dir, capture_output=True, text=True)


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


def run_scenario(engine, board_dir, scenario, state_path):
    setup = subprocess.run(
        php_cmd(os.path.join(REPO, 'tests', 'folders', 'http', 'fixture.php'), 'concurrency-setup', scenario, state_path),
        cwd=board_dir,
        capture_output=True,
        text=True,
    )
    if setup.returncode != 0:
        return False, setup.stderr or setup.stdout
    barrier = multiprocessing.Barrier(2)
    with multiprocessing.Pool(2, initializer=_init_barrier, initargs=(barrier,)) as pool:
        pool.map(_worker, [(scenario, wid, state_path, board_dir) for wid in (0, 1)])
    verify = subprocess.run(
        php_cmd(os.path.join(REPO, 'tests', 'folders', 'http', 'fixture.php'), 'concurrency-verify', scenario, state_path),
        cwd=board_dir,
        capture_output=True,
        text=True,
    )
    ok = verify.returncode == 0
    detail = verify.stdout.strip() or verify.stderr
    try:
        payload = json.loads(detail.splitlines()[-1])
        ok = ok and bool(payload.get('ok'))
    except json.JSONDecodeError:
        pass
    return ok, detail


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--engine', required=True, choices=['sqlite', 'mysql', 'pgsql'])
    p.add_argument('--mybb', default=os.environ.get('MYBB_SOURCE', ''))
    p.add_argument('--scratch', required=True)
    p.add_argument('--port', type=int, default=0)
    a = p.parse_args()
    if not a.mybb or not os.path.isdir(a.mybb):
        sys.exit('give --mybb: a MyBB 1.9 source tree with its vendor/ folder')
    port = a.port or PORTS[a.engine]
    os.makedirs(a.scratch, exist_ok=True)
    passed = 0
    failed = 0
    for scenario in SCENARIOS:
        sub = os.path.join(a.scratch, scenario.lower())
        os.makedirs(sub, exist_ok=True)
        ctx = harness_board.make_board(a.engine, a.mybb, sub, port + int(scenario[1:]), pl_mode='file')
        try:
            from acp import Acp  # noqa: E402

            acp = activate_with_retry(harness_board, ctx)
            prepare_showcases(ctx, acp)
            state_path = os.path.join(sub, 'state.json')
            ok, detail = run_scenario(a.engine, ctx.board, scenario, state_path)
            if ok:
                passed += 1
                print(f'PASS {scenario} ({a.engine})')
            else:
                failed += 1
                print(f'FAIL {scenario} ({a.engine}) {detail[:240]}')
            ctx.close()
        except Exception:
            harness_board.discard_board(ctx, sub)
            raise
    print(f'{passed} passed, {failed} failed')
    sys.exit(1 if failed else 0)


if __name__ == '__main__':
    main()