# Folder domain tests (T5 Batch 1)

`run.php` is an engine-free runner: visibility and schema guards only.

`http/board.py` installs a scratch board on sqlite, mysql and pgsql and exercises folder domain operations through
`FoldersManager` (cross-showcase entry ids, reorder rollback, permission defaults, integrity fixtures). Concurrency races
beyond a single PHP request are not claimed here.

Commands:

```bash
php tests/folders/run.php
python3 tests/folders/http/board.py --engine sqlite --mybb /path/to/mybb19 --scratch /tmp/msc-folders-sqlite
```