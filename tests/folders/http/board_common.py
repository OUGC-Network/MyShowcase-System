#!/usr/bin/env python3
"""Shared helpers for folder board and concurrency runners."""
import os
import shutil
import subprocess


def php_binary() -> str:
    """PHP 8.2 from regression PATH shim, PHP_BIN, or PATH after HERD php82."""
    herd = os.path.join(os.path.expanduser('~'), 'Library', 'Application Support', 'Herd', 'bin', 'php82')
    if os.path.isfile(herd):
        return herd
    return os.environ.get('PHP_BIN') or shutil.which('php') or 'php'


def php_cmd(*args: str) -> list[str]:
    return [php_binary(), *args]


def run_php(script: str, args: list[str], cwd: str, check: bool = True) -> subprocess.CompletedProcess[str]:
    cmd = php_cmd(script, *args)
    return subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, check=check)


def activate_with_retry(harness_board, ctx, attempts: int = 5):
    import time

    last = None

    for attempt in range(attempts):
        time.sleep(0.4 + attempt * 0.25)
        try:
            return harness_board.activate(ctx)
        except RuntimeError as error:
            last = error
            if 'login failed' not in str(error):
                raise
    raise last