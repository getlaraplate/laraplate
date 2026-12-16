# Database copy command

**Status:** Approved 2026-12-16 (asked for by the maintainer to compare the same data on MySQL, PostgreSQL, Oracle and Db2; not built)

**Date:** 2026-12-16

## Problem

Comparing the performance of the supported databases needs the same schema and the same rows on each of them. Nothing in Laraplate moves rows from one connection to another: `migrate:fresh` builds an empty schema and a dump of one engine does not load into another.

## Decision

- Core gets one command, `db:copy {target}`. `target` is a connection name from `config/database.php`. The source is the connection currently set as the default (`database.default`), or the one named by `--source`; it is never a fixed engine.
- **The target is rebuilt first.** The command runs `migrate:fresh` on the target, so the schema is the one the current migrations produce for that engine, then copies the rows. `--no-migrate` skips the rebuild to resume or to copy into a schema prepared by hand.
- **Safe by default.** It refuses a target equal to the source (same connection name, or same host, port and database), and a target whose host is not local (`127.0.0.1`, `localhost`, `::1`, `*.localhost`) unless `--force` is given, because `migrate:fresh` drops every table.
- **What is copied.** Every table of the source that also exists on the target, in foreign-key order, in chunks of `--chunk` rows (default 1000, keyed on the primary key when there is one). `--only` and `--except` take table names. A configurable list of tables that hold nothing worth copying is skipped by default: `migrations` (the target has its own), cache, cache locks, sessions, jobs, job batches, failed jobs. Tables in a foreign-key cycle are copied with the driver's own way to defer constraints; where a driver has none the command stops before copying and names the tables.
- **Values follow the target column, not the source.** A small converter per target driver family (`mysql`/`mariadb`, `pgsql`, `oracle`, `db2`, `sqlite`) maps booleans, JSON, `vector` embeddings, large text and binary, and spatial points. A point is read as longitude and latitude from the source; where the target has a `geolocation` column it is written as a point, and where it has none (Oracle, Db2) latitude and longitude already carry it and the column is left out.
- **After the copy**, identity columns and sequences are set to the highest id copied, for every driver that needs it, so the next insert does not collide.
- **The report is the proof.** The command prints, per table, the row count on the source and on the target, and a summary. It exits with failure when any count differs or any table could not be copied. Nothing is copied that the target does not accept silently: a row that fails stops the table with the table, the chunk and the driver message, and never logs a binding.
- Copy runs per table in a transaction on the target where the driver allows DDL-free writes; the source is read-only throughout.

## Approaches considered

1. **A command in Core, converting by target column (chosen).** Reuses the application's own connections and the schema Laravel builds, works for any pair of drivers, and is testable on SQLite in the normal suite.
2. **A one-off script outside the repo.** Faster for one comparison, but untested, easy to lose, and the next engine or the next person redoes it.
3. **A generic ETL tool (pgloader, an ODBC bridge).** Handles volume well, but each tool covers some pairs only (pgloader: MySQL to PostgreSQL), none builds the Laraplate schema, and none knows `vector` or the missing `geolocation` columns.

## Non-goals

- Incremental or two-way synchronisation; a copy is a full load into an empty schema.
- Translating a schema between engines: the target schema always comes from the migrations.
- Masking or anonymising data.
- Being the production migration path between engines. It is a development and benchmarking tool.

## Anti-goals

- Never writing to the source, and never dropping anything on a non-local target without `--force`.
- Never reporting success on a count mismatch.
- No knowledge of any specific importer or module table in the generic copy; module tables are found from the schema.

## Tests

On SQLite pairs in the normal suite: the source is the default connection and `--source` overrides it; a target equal to the source and a non-local target without `--force` are refused; `--only`, `--except` and the default skip list; foreign-key order; booleans, JSON and large values arrive intact; a count mismatch gives a failing exit code and a table that fails names itself; the sequence sync after the copy. Driver-specific converters have unit tests on their output; the Oracle, Db2 and PostgreSQL runs are checked by hand against the containers and recorded in the delivery status.

## Left to the builder

The exact converter API, the config key of the skip list (`core.db_copy.skip_tables`), and the Oracle and Db2 ways to defer constraints and set identity values, to be confirmed against the installed drivers.
