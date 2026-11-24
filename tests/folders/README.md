# Folder domain tests (T5 Batch 1)

`run.php` is an engine-free runner: visibility and schema guards only. Showcase-row locking and constraint races are
exercised on temporary boards through `FoldersManager` once folder data exists on a board; three-engine concurrency
requires the owner scratch MySQL and PostgreSQL servers (see `tests/FINAL-REGRESSION.md`).

Command:

```bash
php tests/folders/run.php
```