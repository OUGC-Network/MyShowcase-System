#!/usr/bin/env python3
"""Folder domain checks on a temporary board (T5 Batch 1 corrective). Three engines via --engine.

    python3 tests/folders/http/board.py --engine sqlite|mysql|pgsql --mybb DIR --scratch DIR [--port N] [--db-driver mysqli|pgsql]
"""
import argparse
import json
import os
import subprocess
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, '..', '..', '..'))
sys.path.insert(0, os.path.join(REPO, 'tests', 'json-sync', 'http'))

import board as harness_board  # noqa: E402
from acp import Acp  # noqa: E402

sys.path.insert(0, HERE)
from board_common import (  # noqa: E402
    activate_with_retry,
    php_cmd,
    restart_scratch_board_server,
    switch_scratch_native_driver,
    verify_runtime_driver,
)


def php_fixture(ctx, command: str = 'run-checks'):
    script = os.path.join(REPO, 'tests', 'folders', 'http', 'fixture.php')
    r = subprocess.run(php_cmd(script, command), cwd=ctx.board, capture_output=True, text=True)
    lines = r.stdout.splitlines()
    for line in lines:
        if line.startswith('PASS ') or line.startswith('FAIL '):
            print(line)
    payload_lines = [l for l in lines if l.strip().startswith('{')]
    if r.returncode not in (0, 1):
        print(r.stdout[-2000:], r.stderr[-500:])
        sys.exit(f'fixture failed exit {r.returncode}')
    if not payload_lines:
        if 'SQL Error' in r.stdout:
            idx = r.stdout.find('SQL Error')
            print(r.stdout[idx : idx + 600].strip())
        elif r.stderr.strip():
            print(r.stderr[-2000:].strip())
        sys.exit('fixture produced no output')
    result = json.loads(payload_lines[-1])
    passes = int(result.get('passes', 0))
    if passes <= 0:
        sys.exit('fixture produced no checks')

    return result


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--engine', required=True, choices=['sqlite', 'mysql', 'pgsql'])
    p.add_argument('--mybb', default=os.environ.get('MYBB_SOURCE', ''))
    p.add_argument('--scratch', required=True)
    p.add_argument('--port', type=int, default=0)
    p.add_argument('--command', default='run-checks', choices=['run-checks', 'transaction-ownership'])
    p.add_argument('--db-driver', default='', choices=['', 'mysqli', 'pgsql'])
    a = p.parse_args()

    if a.db_driver and a.engine not in ('mysql', 'pgsql'):
        sys.exit('--db-driver is only valid with --engine mysql or pgsql')

    if not a.mybb or not os.path.isdir(a.mybb):
        sys.exit('give --mybb: a MyBB 1.9 source tree with its vendor/ folder')

    port = a.port or {'sqlite': 18450, 'mysql': 18451, 'pgsql': 18452}[a.engine]
    os.makedirs(a.scratch, exist_ok=True)
    suffix = f'_{a.db_driver}' if a.db_driver else ''
    dbname = f'myshowcase_verify_{a.engine}{suffix}_{os.getpid()}'

    ctx = harness_board.make_board(a.engine, a.mybb, a.scratch, port, pl_mode='file', dbname=dbname)
    exit_code = 2
    try:
        subprocess.run(
            php_cmd(os.path.join(REPO, 'tests/folders/http/clear_admin_lockout.php')),
            cwd=ctx.board,
            check=True,
            capture_output=True,
            text=True,
        )
        acp = activate_with_retry(harness_board, ctx)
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
        if a.db_driver:
            ctx.stop()
            switch_scratch_native_driver(ctx.board, a.db_driver)
            restart_scratch_board_server(ctx, a.scratch, port)
            expected = {
                'mysqli': ('DB_MySQLi', 'mysqli'),
                'pgsql': ('DB_PgSQL', 'PgSql\\Connection'),
            }[a.db_driver]
            verify_runtime_driver(ctx.board, expected[0], expected[1])
        result = php_fixture(ctx, a.command)
        passes = int(result.get('passes', 0))
        failures = result.get('failures', [])
        for name in failures:
            print('FAIL ' + name)
        print(f'{passes} passed, {len(failures)} failed')
        exit_code = 1 if failures else 0
    except Exception:
        exit_code = 2
        raise
    finally:
        harness_board.discard_board(ctx, a.scratch)
        if os.path.isdir(ctx.board):
            sys.exit('scratch board directory was not removed')
    sys.exit(exit_code)


if __name__ == '__main__':
    main()