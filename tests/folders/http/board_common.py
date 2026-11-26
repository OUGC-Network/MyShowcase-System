#!/usr/bin/env python3
"""Shared helpers for folder board and concurrency runners."""
import os
import shutil
import subprocess


def php_binary() -> str:
    """Regression-selected PHP: PHP_BIN, PATH php, then common local 8.2."""
    chosen = os.environ.get('PHP_BIN') or shutil.which('php')
    if chosen:
        return chosen
    herd = os.path.join(os.path.expanduser('~'), 'Library', 'Application Support', 'Herd', 'bin', 'php82')
    if os.path.isfile(herd):
        return herd
    return 'php'


def php_cmd(*args: str) -> list[str]:
    return [php_binary(), *args]


def run_php(script: str, args: list[str], cwd: str, check: bool = True) -> subprocess.CompletedProcess[str]:
    cmd = php_cmd(script, *args)
    return subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, check=check)


def clear_admin_lockout(board_dir: str) -> None:
    script = os.path.join(os.path.dirname(__file__), 'clear_admin_lockout.php')
    run_php(script, [], board_dir, check=True)


def resolve_cli_db_engine(engine: str, db_driver: str = '') -> str:
    if db_driver:
        return db_driver

    return {'sqlite': 'sqlite', 'mysql': 'mysql', 'pgsql': 'pgsql'}[engine]


def activate_with_retry(harness_board, ctx, attempts: int = 12):
    import time

    last = None

    for attempt in range(attempts):
        clear_admin_lockout(ctx.board)
        time.sleep(0.5 + attempt * 0.35)
        try:
            return harness_board.activate(ctx)
        except RuntimeError as error:
            last = error
            if 'login failed' not in str(error):
                raise
    raise last