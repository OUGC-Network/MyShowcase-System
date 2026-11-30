# Folder domain tests (T5 Batch 1)

Engine-free checks (no board):

- `php tests/folders/run.php` — schema/visibility guards on `TABLES_DATA` (six checks).
- `php tests/folders/coordinator_contract.php` — coordinator contract checks (PDO/sqlite paths offline; full 24-check suite needs live approved MySQL 3307 and PostgreSQL 5433 scratch endpoints).

Installed-board checks (one fresh scratch board per run; use a **new empty** `--scratch` directory and a free `--port`):

- `python3 tests/folders/http/board.py` — domain, lifecycle, integrity corruption, and R11 transaction ownership via `fixture.php run-checks` (includes `transaction_ownership.inc.php`).
- `python3 tests/folders/http/concurrency.py` — C01–C10 multiprocessing scenarios (default `concurrent`; optional `--race-order contention_config_lock` for acquired-lock contention).

`tests/features/http/fresh_install.py` (not under this folder) validates installed folder table metadata, config defaults, and uninstall drops the folder tables on all three engines.

Complete extended regression (`tests/run_final_regression.py`, 98 invocations when sqlite+mysql+pgsql are selected) remains **Batch 4**; Batch 1 adds A19, B23a, and B23b to the manifest in `tests/FINAL-REGRESSION.md`.

```bash
export PHP_BIN="/path/to/php82"   # required; driver prepends it on PATH
php tests/folders/run.php
python3 tests/folders/http/board.py --engine sqlite --mybb /path/to/mybb19 --scratch /tmp/msc-folders-board --port 29510
python3 tests/folders/http/concurrency.py --engine sqlite --mybb /path/to/mybb19 --scratch /tmp/msc-folders-conc --port 29520
```