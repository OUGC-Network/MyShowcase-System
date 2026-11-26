#!/usr/bin/env python3
"""Shared helpers for folder board and concurrency runners."""
import json
import os
import re
import shutil
import subprocess
import time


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


NATIVE_DRIVER_PDO_TYPES = {
    'mysqli': 'mysql_pdo',
    'pgsql': 'pgsql_pdo',
}


def switch_scratch_native_driver(board_dir: str, native: str) -> None:
    """Switch a PDO-installed scratch board to mysqli or legacy pgsql (scratch config only)."""
    if native not in NATIVE_DRIVER_PDO_TYPES:
        raise ValueError(f'unsupported native driver {native}')

    pdo_type = NATIVE_DRIVER_PDO_TYPES[native]
    config_path = os.path.join(board_dir, 'inc', 'config.php')
    text = open(config_path).read()
    pattern = re.compile(r"(\$config\['database'\]\['type'\]\s*=\s*')" + re.escape(pdo_type) + r"';")
    if not pattern.search(text):
        raise RuntimeError(f'scratch config missing expected PDO type {pdo_type}')

    open(config_path, 'w').write(pattern.sub(r"\1" + native + "';", text, count=1))


def restart_scratch_board_server(ctx, scratch: str, port: int) -> None:
    ctx.stop()
    log = os.path.join(scratch, f'php_{ctx.engine}.log')
    ctx.server = subprocess.Popen(
        php_cmd('-S', f'127.0.0.1:{port}', '-t', ctx.board),
        stdout=open(log, 'w'),
        stderr=subprocess.STDOUT,
    )
    time.sleep(1.5)


def verify_runtime_driver(board_dir: str, expected_driver: str, expected_write: str) -> dict:
    script = os.path.join(os.path.dirname(__file__), 'verify_runtime_driver.php')
    result = run_php(script, [], board_dir, check=True)
    lines = [line for line in result.stdout.splitlines() if line.strip().startswith('{')]

    if not lines:
        raise RuntimeError('runtime driver probe produced no JSON')

    payload = json.loads(lines[-1])

    if payload.get('driver') != expected_driver:
        raise RuntimeError(f'expected runtime driver {expected_driver}, observed {payload!r}')

    write_link = str(payload.get('write_link') or '')

    if expected_write not in write_link:
        raise RuntimeError(f'expected write link containing {expected_write!r}, observed {payload!r}')

    return payload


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