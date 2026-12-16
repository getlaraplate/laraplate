---
status: open
module: core
created_on: 2026-12-16
---
# Database Copy Command Implementation Plan

> **For agentic workers:** execute task by task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Goal:** `php artisan db:copy {target}` rebuilds the target connection with the migrations and copies into it every table of the default connection, then prints a per-table count report and fails on any difference.

**Architecture:** Classes in `Modules/Core/app/Database/Copy/`: a `DatabaseCopier` that guards, migrates and orchestrates, a `TableOrder` that sorts tables by foreign keys, a `TableCopier` that moves one table in chunks, a `ValueConverter` that adapts a row to the target column types per driver family, a `LoadMode` that switches foreign keys and triggers off and on around the load, and a `SequenceSync` that realigns identity columns. `DatabaseCopyCommand` is a thin wrapper registered in `CoreServiceProvider`.

**Tech Stack:** PHP 8.5, Laravel 13, Pest. Module: `Core`.

**Spec:** `docs/superpowers/specs/2026-12-16-database-copy-command-design.md`.

## Global Constraints

- Every PHP file starts with `declare(strict_types=1);`; explicit types, closure parameters included; braces on every control structure; `final`, `readonly` where siblings are; type coverage stays at 100% (`composer test:type-coverage`), never widened to `mixed`.
- Run Pint from the laraplate root on explicit files (`.ai/rules/modules.md`).
- Tests live in `Modules/Core/tests`, run on SQLite; stubs go in `tests/Stubs`.

## Task 1: Configuration and the guard

- [x] Add `core.db_copy.skip_tables` (migrations, cache, cache_locks, sessions, jobs, job_batches, failed_jobs) and `core.db_copy.chunk` to `Modules/Core/config/config.php`.
- [x] `DatabaseCopier::assertCopyable()` refuses a target equal to the source and a non-local target without `--force`; tested.

## Task 2: Table order and one-table copy

- [x] `TableOrder` returns the tables of the target in foreign-key order and names tables left in a cycle; tested on SQLite with parents, children and a cycle.
- [x] `TableCopier` copies one table in chunks (keyed on the primary key when there is one) and returns the number of rows; tested including a table without a primary key and a failing chunk that names table and chunk.

## Task 3: Value conversion per driver family

- [x] `ValueConverter` adapts booleans, JSON, `vector`, large text and binary, and spatial points to the target column type, per driver family; unit-tested for every family on its output.

## Task 4: Sequences and the report

- [x] `SequenceSync` realigns identity columns and sequences for the drivers that need it.
- [x] `DatabaseCopier` returns a per-table report of source and target counts, and a failing result on any difference or any table that could not be copied.

## Task 5: The command

- [x] `DatabaseCopyCommand` (`db:copy {target} {--source=} {--no-migrate} {--only=*} {--except=*} {--chunk=} {--force}`), registered in `CoreServiceProvider`; feature-tested for exit code and output.

## Task 6: Documentation and the real engines

- [x] Core README (config and options) and `Modules/Core/docs/rag/` page for the command.
- [ ] Run against PostgreSQL, Oracle and Db2 containers; record the outcome of each in the delivery status. Done 2026-12-16: PostgreSQL 17 (217 tables, counts equal, the 7 skipped tables aside) and Oracle 26ai Free (217 tables, every foreign key and trigger enabled again). Db2 LUW open: `migrate:fresh` stops in Laravel's `getLastBatchNumber()` because `max(batch)` on the empty `migrations` table comes back from the ODBC CLI driver as a garbage string instead of NULL, before `db:copy` copies anything.
