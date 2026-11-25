# Folder domain tests (T5 Batch 1)

`run.php` is an engine-free runner: visibility, schema guards, and transaction ownership.

`http/board.py` installs a scratch board on sqlite, mysql and pgsql and exercises folder domain operations through
`FoldersManager` (cross-showcase entry ids, reorder rollback, permission defaults, integrity corruption fixtures,
lifecycle hooks).

`http/concurrency.py` runs scenarios C01–C10 per engine with multiprocessing barriers (one fresh board per scenario).

Commands:

```bash
php tests/folders/run.php
python3 tests/folders/http/board.py --engine sqlite --mybb /path/to/mybb19 --scratch /tmp/msc-folders-sqlite
python3 tests/folders/http/concurrency.py --engine sqlite --mybb /path/to/mybb19 --scratch /tmp/msc-folders-conc-sqlite
```

Use PHP 8.2 on `PATH` (or `PHP_BIN`). The final regression driver prepends its `--php` shim like other board runners.