---
created_on: 2026-12-10
module: core, cms
status: completed
---
# IBM Db2 LUW as a primary database, tested in CI (phase 2). Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax; tick each one when it finishes, in the same work block.

**Goal:** `php artisan migrate:fresh --seed` and the `db2` Pest group pass on Db2 for Linux, Unix and Windows (LUW) in the Db2 Community Edition container, locally and in a CI job on every pull request (phase 2 gate of the spec).

**Architecture:** The fork `swolley/laravel-db2` turns its thin `db2_expressc_odbc` variant into a full LUW driver: a connector that speaks the IBM Data Server Driver's DSN, `SYSCAT` introspection, a `dropAllTables` that also clears foreign keys and triggers, `truncate ... immediate` and stored generated columns. Laraplate adds a `db2_luw` connection, moves its Db2 triggers to single-event form and its live unique keys to a portable `live_key` column (one path for both variants), then runs the `db2` group against the container and in GitHub Actions.

**Tech Stack:** PHP 8.5, Laravel 13, Pest, the fork's `laraplate` branch, Db2 12.1 Community Edition (`icr.io/db2_community/db2`), `pdo_odbc` built with PHP's `ibm-db2` flavour, linked directly against IBM's public Data Server Driver for ODBC and CLI (no unixODBC).

**Spec:** `../specs/2026-11-17-db2-support-design.md` (approved by the user on 2026-11-26). Phase 1 plan: `2026-11-26-db2-support.md`.

## Connection spike (2026-12-10)

Run on Db2 12.1.6.0 in the Community Edition container, `127.0.0.1:50000`, database `LARAPLAT`, codeset UTF-8; setup took about 20 seconds after the image pull and the container holds about 1 GB of RAM. Script and output stayed in the session scratchpad; the facts that drive this plan:

| Check | Result |
|---|---|
| `pdo_odbc` with `DRIVER=/path/libdb2.so;DATABASE=..;HOSTNAME=..;PORT=..;PROTOCOL=TCPIP` | connects, no unixODBC registration needed |
| `pdo_odbc` and the `ibm_db2` extension loaded together | both work against LUW (the IBM i conflict `SQL1013N` does not appear) |
| Rollback, UTF-8 round trip (`città €✓ 日本`), `JSON_VALUE`, `BOOLEAN` columns, `LOWER(?)`, boolean predicate as a value | ok |
| `SYSCAT.TABLES` / `SYSCAT.COLUMNS` | ok; `information_schema` and `QSYS2` do not exist |
| Single-event trigger with `BEGIN ATOMIC`, `SIGNAL SQLSTATE '75001'`, `REGEXP_LIKE`, `REGEXP_SUBSTR` | ok |
| `BEFORE INSERT OR UPDATE ... FOR EACH ROW SET ...` and `... BEGIN ATOMIC ... END` | **refused**, `SQL0104N` at `OR UPDATE`; only the compiled `BEGIN ... END` body accepts two events |
| Two single-event triggers (`BEFORE INSERT`, `BEFORE UPDATE`) with a single `SET` | ok; a `BEFORE INSERT` trigger already sees the identity value of `N.ID` |
| `CREATE UNIQUE WHERE NOT NULL INDEX` (IBM i form) | **refused** on LUW |
| `CREATE UNIQUE INDEX ... EXCLUDE NULL KEYS` (the spec's LUW form) | **wrong for live keys**: a key is excluded only when *all* its columns are NULL, so two deleted rows with the same `(code, tenant, NULL)` collide (`23505`) |
| Unique index on `(code, live_key)`, `live_key` = 0 when live and `id` when deleted, kept by two triggers | ok: deleted duplicates accepted, live duplicate and restore over a live row refused |
| `TRUNCATE TABLE t` | refused, needs `IMMEDIATE` |
| `TRUNCATE TABLE t IMMEDIATE` inside a transaction after a write | refused, `SQL0428N` (`25001`): only the first statement of a unit of work |
| `DROP TABLE` | leaves the table's triggers in `SYSCAT.TRIGGERS` as inoperative (`VALID = 'X'`) |
| Expression-based generated column, also over an identity column | accepted |
| `pdo_odbc` through unixODBC with the public driver's `libdb2.so` (12.1.4, also 12.1 from `/opt/db2-odbc-cli`) | **unusable** (found in Task 2): every NULL `VARCHAR` comes back with a garbage length and PHP tries to allocate 4 GB. `libdb2.so` is built without `ODBC64` (4-byte `SQLLEN`, `int` handles); the `ODBC64` library `libdb2o.so` is not in the public tarball, and the container's copy needs a Db2 instance |
| `pdo_ibm` 1.7.1 (built from `php/pecl-database-pdo_ibm` at 3aaa857) | **unusable**: LOB columns come back as lazy streams read with `SQLGetData` only when PHP reads them; a CLOB followed by another LOB reads empty, and a stream read after `fetchAll` (what Laravel uses) crashes PHP with a segfault. Laraplate's `json` and `mediumText`/`longText` are CLOBs |
| `pdo_odbc` from PHP 8.5.13 source, `./configure --with-pdo-odbc=ibm-db2,<clidriver>` (`CFLAGS=-Wno-int-conversion`) | ok: NULLs, CLOB and DBCLOB up to 20000 characters, UTF-8, `fetchAll`, prepared and direct; `DRIVER=` is ignored, so `DRIVER=<path>;`, `DRIVER=;` and no `DRIVER` all connect; BLOBs come back as hex strings, as through any `pdo_odbc`. It replaces the system `pdo_odbc` (one per PHP) |

Decisions taken from it, recorded here because they diverge from or settle the spec:

- **`pdo_odbc` built for `ibm-db2`, not `pdo_ibm` and not unixODBC** (spec, left to the builder; revised on 2026-12-10 after Task 2). The unixODBC path breaks on every NULL string and `pdo_ibm` breaks on CLOBs (spike table). The `ibm-db2` flavour is a stock PHP build option, keeps the `odbc:` DSN of Task 1 unchanged and reads LOBs as strings. Cost: LUW needs a `pdo_odbc` compiled against the IBM driver, which replaces the system one, so one PHP configuration cannot serve IBM i (unixODBC with IBM i Access) and LUW at once; local runs use a dedicated `PHP_INI_SCAN_DIR`. `DB2_LUW_ODBC_DRIVER` stays for unixODBC setups with an `ODBC64` `libdb2o.so`.
- **Live unique keys use `live_key` on both Db2 variants**, not `EXCLUDE NULL KEYS` (spec divergence, the spec's LUW form fails on deleted duplicates). It also replaces the IBM i `UNIQUE WHERE NOT NULL` form, so one plain `CREATE UNIQUE INDEX` serves both variants and is the one CI proves. Cost: on Db2 a unique index treats NULLs as equal, so two live rows that differ only by a NULL in a nullable key column collide, unlike MySQL and PostgreSQL. Documented, not worked around.
- **Derived columns stay triggers on LUW** (spec: one path in phase 2, generated columns "later"). Each multi-event trigger becomes two single-event triggers on both variants.

## Global Constraints

- The fork stays a generic Laravel Db2 driver: no Laraplate names, tables or behaviour in it. Tests there use only the table names in the fork's `.claude/fixture-tables.txt` (`products`, `product_stock`, `orders`, `order_lines`, `customers`, `users`); a hook enforces it.
- Each fork topic branch starts from the branch it extends (named per task) and carries unit tests on compiled SQL in `tests/Unit`. It is merged into the fork's `laraplate` integration branch, which Laraplate requires as `easi-power/laravel-db2: dev-laraplate`. No upstream pull request is opened: whether and when is the user's decision, and its text is shown to the user before anything is published.
- The fork keeps the upstream driver name `db2_expressc_odbc` for LUW and `DB2ExpressCGrammar` as its schema grammar; the IBM i drivers (`db2_ibmi_odbc`, `db2_ibmi_ibm`) keep their behaviour unless a task says otherwise.
- No IBM binary (ODBC or CLI driver, Db2 image) is committed anywhere. CI downloads them at run time.
- A branch on the driver uses `Db2Drivers::family()`, `Db2Drivers::isIbmi()` or `Db2Drivers::isLuw()` (Task 5), never a driver name by hand.
- Laraplate rules: `declare(strict_types=1)`, `vendor/bin/pint --dirty`, type coverage 100 % (`composer test:type-coverage`), never `mixed` to pass it, tests in the module's `tests/`, stubs only in `tests/Stubs/`, `vendor/bin/pest` (never `php artisan test`), no cached config.
- The default suite stays on SQLite. Every Db2 arm is proven there by tests on the SQL it builds through `Modules\Core\Tests\Stubs\Database\Db2PretendConnection` (driver parameter `db2_expressc_odbc` for LUW); the container run is the gate.
- Schema changes to Laraplate's own tables are folded into their create migrations: pre-stable, `migrate:fresh` is the upgrade path.
- No public claim about Db2 (README badge, website, docs) before the gate holds and the user has chosen the wording. The spec's phase 2 claim names both variants, but Db2 for i never passed its own gate (phase 1 delivery status), so the claim is the user's call.
- Module work lands through a branch and a pull request per repository (Core, CMS, root); the user merges. Commits carry no `Co-Authored-By` trailer.

## Review Focus

1. **Two soft-deleted rows with the same natural key.** Delete a tag translation, create it again, delete it again: both deleted rows must stay, and only one live row may exist. This is the case the spec's `EXCLUDE NULL KEYS` form gets wrong. Pinned in Task 6 (compiled SQL) and Task 7 (a `db2` group test on `tags_translations`).
2. **`migrate:fresh` on a schema that already holds tables, views and triggers.** Expected: nothing left behind, in particular no inoperative trigger (`SYSCAT.TRIGGERS.VALID = 'X'`) from a dropped table or from a migration that no longer exists. Pinned in Task 3 (drop statements per catalog row) and Task 7 (catalog assertion after `migrate:fresh`).
3. **A lower-case or padded schema name in `DB_SCHEMA`.** The catalog stores `LARAPLATE`; every catalog query must upper-case the configured name, as the IBM i queries do. Pinned in Task 2 and Task 3.
4. **`truncate()` after a write in the same transaction.** LUW refuses it with `SQL0428N`. Expected: Laravel's `QueryException` surfaces with that state, nothing is silently turned into a `DELETE`; the limit is documented. Pinned in Task 4 (compiled SQL) and Task 7 (a `db2` group test asserting the exception).
5. **The IBM Data Server Driver named by path or by unixODBC name, or not at all.** `DB2_LUW_ODBC_DRIVER` may hold a path, a registered name such as `{IBM DB2 ODBC DRIVER}` (both go into `DRIVER=` unchanged, braces kept) or nothing, which the `ibm-db2` build accepts. Pinned in Task 1; the empty case in Task 7's run.

---

## Stage A. The fork (`swolley/laravel-db2`)

Work in a fresh clone of the fork, never inside `vendor/`. Run the fork's suite with `./vendor/bin/pest --display-warnings`.

### Task 1: LUW connector (branch `feat/luw-odbc-connector`, from `master`)

Today `db2_expressc_odbc` goes through `ODBCConnector`, whose DSN carries the IBM i Access keyword `System=`; the IBM Data Server Driver needs `DATABASE`, `HOSTNAME`, `PORT`, `PROTOCOL`.

**Files:**
- Create: `src/Database/Connectors/ODBCExpressCConnector.php`
- Modify: `src/DB2ServiceProvider.php` (the `match` that picks the connector)
- Test: `tests/Unit/ODBCExpressCConnectorTest.php`

**Interfaces:**
- Produces: `ODBCExpressCConnector extends DB2Connector` with `protected function getDsn(array $config): string`; `db2_expressc_odbc` resolves to it. `db2_ibmi_odbc` keeps `ODBCConnector`.

- [x] **Step 1: Write the failing tests**
  - `it('builds a TCP/IP DSN when a port is configured')`: config `driverName` `/opt/ibm/clidriver/lib/libdb2.so`, `host` `db.example.test`, `port` `50000`, `database` `SHOP` gives exactly `odbc:DRIVER=/opt/ibm/clidriver/lib/libdb2.so;DATABASE=SHOP;HOSTNAME=db.example.test;PORT=50000;PROTOCOL=TCPIP`.
  - `it('builds a catalogued-alias DSN without a port')`: `driverName` `{IBM DB2 ODBC DRIVER}`, `database` `SHOP`, no `port` gives `odbc:DRIVER={IBM DB2 ODBC DRIVER};DATABASE=SHOP`.
  - `it('appends odbc_keywords after the connection keywords')`: `odbc_keywords` `['CurrentSchema' => 'APP']` ends the DSN with `;CurrentSchema=APP`.
  - `it('resolves db2_expressc_odbc to the LUW connector')` and `it('keeps the IBM i connector for db2_ibmi_odbc')`, through the service provider registration as `DB2ServiceProviderTest` already does.
- [x] **Step 2: Run them and see them fail** (`./vendor/bin/pest tests/Unit/ODBCExpressCConnectorTest.php`): class not found.
- [x] **Step 3: Implement `ODBCExpressCConnector::getDsn()`** and switch the provider's `db2_expressc_odbc` arm to it. No `System=` keyword; `odbc_keywords` appended in the existing `Name=value` form.
- [x] **Step 4: Run the whole fork suite** and see it pass.
- [x] **Step 5: Commit** `feat(connector): connect Db2 LUW through the IBM Data Server Driver DSN`.

### Task 2: LUW introspection through `SYSCAT` (branch `feat/luw-introspection`, from `feat/ibmi-introspection`)

`DB2ExpressCGrammar` today overrides two methods with `syspublic` views of the Oracle-compatibility mode, which a default LUW database does not have (`compileColumnExists` reads index columns). Every other catalog query falls through to `QSYS2`.

**Files:**
- Modify: `src/Database/Schema/Grammars/DB2ExpressCGrammar.php`
- Test: `tests/Unit/DB2ExpressCIntrospectionTest.php`

**Interfaces:**
- Consumes: `DB2Grammar::compileCatalogSchemaClause($schema, string $column): string` (upper-cases, filters empty names) and the result aliases the IBM i queries return, which `DB2Processor` already maps.
- Produces: `DB2ExpressCGrammar` overrides `compileTableExists`, `compileColumnExists`, `compileSchemas`, `compileTables`, `compileViews`, `compileColumns`, `compileIndexes`, `compileForeignKeys`, reading `SYSCAT.TABLES` (`TYPE = 'T'`), `SYSCAT.COLUMNS`, `SYSCAT.SCHEMATA`, `SYSCAT.VIEWS`, `SYSCAT.INDEXES` with `SYSCAT.INDEXCOLUSE`, `SYSCAT.REFERENCES` with `SYSCAT.KEYCOLUSE`. Each query returns the **same column aliases and value forms** as its IBM i sibling (`is_nullable`, `has_default`, `is_identity`, `kind` `P`/`U`/`I`, `is_unique`, `update_rule`/`delete_rule` as `CASCADE`, `SET NULL`, `RESTRICT`, `NO ACTION`), so `DB2Processor` needs no LUW branch. LUW's one-letter codes (`NULLS` `Y`/`N`, `IDENTITY` `Y`/`N`, `UNIQUERULE` `P`/`U`/`D`, `DELETERULE` `A`/`C`/`N`/`R`) are translated with `CASE` in the SQL.

- [x] **Step 1: Write the failing tests.** One per method, asserting the compiled SQL reads `syscat.` and never `qsys2.` or `syspublic.`, plus:
  - `it('upper-cases the configured schema in every catalog query')`: schema `shop` appears as `'SHOP'`.
  - `it('maps LUW rule codes to the words Laravel expects')`: `compileForeignKeys` contains `when 'C' then 'CASCADE'` and `when 'N' then 'SET NULL'`.
  - `it('processes LUW columns into the standard shape')`: feed `DB2Processor::processColumns` a row shaped like the new query's result and assert `nullable`, `default`, `auto_increment` as for an IBM i row.
- [x] **Step 2: Run and see them fail.**
- [x] **Step 3: Implement the eight overrides**; drop the two `syspublic` ones.
- [x] **Step 4: Run the whole fork suite.**
- [x] **Step 5: Commit** `feat(schema): introspect Db2 LUW through the SYSCAT catalog`.

### Task 3: LUW `dropAllTables` and `dropAllViews` (branch `feat/luw-drop-all`, from `fix/drop-all-tables`)

On LUW `Builder::getAllTables()` uses `compileGetAllTables()`, which reads `information_schema`; foreign keys are not dropped first; triggers of dropped tables stay in the catalog as inoperative.

**Files:**
- Modify: `src/Database/Schema/Builder.php`, `src/Database/Schema/Grammars/DB2ExpressCGrammar.php`
- Test: `tests/Unit/DB2DropAllTablesTest.php` (extend)

**Interfaces:**
- Produces on `DB2ExpressCGrammar`: `compileGetAllTables(): string` override (`SYSCAT.TABLES`, `TYPE = 'T'`, one `?` for the schema, same `schema.table` first column as today); `compileGetAllLuwViews(): string`; `compileGetAllLuwForeignKeys(): string` returning `table_schema`, `table_name`, `constraint_name` like `compileGetAllIbmiForeignKeys()`; `compileGetAllLuwTriggers(): string` returning `trigger_schema`, `trigger_name`; `compileDropTrigger(string $schema, string $trigger): string`.
- `Builder::dropAllTables()` on `db2_expressc_odbc`: foreign keys, then triggers, then tables. `dropAllViews()` on LUW reads `compileGetAllLuwViews()`. The schema bound to `?` is upper-cased.

- [x] **Step 1: Write the failing tests** with `FakePDO`, as the existing drop tests do:
  - `it('drops LUW foreign keys, then triggers, then tables')`: catalog rows for one foreign key on `order_lines`, one trigger on `orders`, tables `orders` and `order_lines`; assert the statement order `alter table ... drop constraint`, `drop trigger`, `drop table`, `drop table`.
  - `it('drops a trigger left inoperative by an earlier drop')`: a trigger row whose table no longer exists is still dropped.
  - `it('reads LUW views from SYSCAT')`.
  - `it('binds the schema upper-cased')`: configured `shop` binds `SHOP`.
- [x] **Step 2: Run and see them fail.**
- [x] **Step 3: Implement** the grammar methods and the LUW arm of the builder, next to the IBM i arm (`isIbmi()` stays; add a private `isLuw()`).
- [x] **Step 4: Run the whole fork suite.**
- [x] **Step 5: Commit** `fix(schema): drop LUW foreign keys and triggers before tables`.

### Task 4: `truncate ... immediate` and stored generated columns on LUW (branch `feat/luw-sql`, from `master`)

**Files:**
- Modify: `src/Database/Query/Grammars/DB2Grammar.php`, `src/Database/Schema/Grammars/DB2ExpressCGrammar.php`, `README.md` (a short LUW section: driver name, DSN keys, the truncate limit)
- Test: `tests/Unit/DB2ExpressCSqlTest.php`

**Interfaces:**
- Produces: query `compileTruncate(Builder $query): array` returns `['truncate table <table> immediate' => []]` when the connection driver is `db2_expressc_odbc`, the inherited form otherwise. `DB2ExpressCGrammar` adds `StoredAs` and `VirtualAs` to its modifiers: `modifyStoredAs` gives ` generated always as (<expression>)`; `modifyVirtualAs` throws `LogicException` with `Db2 LUW has no virtual generated columns, use storedAs()`.

- [x] **Step 1: Write the failing tests**
  - `it('truncates LUW tables with immediate')` on `products`, and `it('keeps the plain truncate on IBM i')`.
  - `it('compiles a stored generated column on LUW')`: `$table->integer('total')->storedAs('price * quantity')` on `order_lines` contains `generated always as (price * quantity)`.
  - `it('refuses a virtual generated column on LUW')`.
- [x] **Step 2: Run and see them fail.**
- [x] **Step 3: Implement**, and write the README section, stating that `truncate` must be the first statement of a unit of work on LUW (`SQL0428N`).
- [x] **Step 4: Run the whole fork suite.**
- [x] **Step 5: Commit** `feat(grammar): truncate immediate and stored generated columns on Db2 LUW`.

### Task 4b: Integrate the LUW branches

- [x] **Step 1:** On the fork's `laraplate` branch, merge `feat/luw-odbc-connector`, `feat/luw-introspection`, `feat/luw-drop-all`, `feat/luw-sql` (each `--no-ff`), run the whole suite, push `laraplate` and the four topic branches.

## Stage B. Laraplate

Laraplate work goes in a worktree per repository off `master`, one pull request per repository.

### Task 5: Dependency, `db2_luw` connection, `Db2Drivers::isLuw()`, test-run guard

**Files:**
- Modify: `composer.lock` (`composer update easi-power/laravel-db2`), `config/database.php`, `.env.example`, `phpunit.db2.xml`, `tests/Support/TestEnvironmentGuard.php`, `Modules/Core/app/Support/Db2Drivers.php`, `Modules/Core/README.md` (env vars only; behaviour docs are Task 9)
- Test: `Modules/Core/tests/Unit/Support/Db2DriversTest.php`, `tests/Unit/TestEnvironmentGuardTest.php` (extend)

**Interfaces:**
- Produces: `Db2Drivers::isLuw(string $driver): bool`, true only for `db2_expressc_odbc`; class doc no longer says every arm emits IBM i SQL. Connection `db2_luw`: `driver` `db2_expressc_odbc`, `driverName` `env('DB2_LUW_ODBC_DRIVER', '')` (empty is valid with the `ibm-db2` build), `host`/`port` (default `50000`)/`database`/`username`/`password`/`prefix`/`schema` from the same `DB_*` keys as `db2`, `quote_reserved_words` and `schema_transactions` `true`, `date_format` `Y-m-d H:i:s`, `options` `PDO::ATTR_CASE => PDO::CASE_LOWER`, no `odbc_keywords`, no `ccsid` (the database codeset is UTF-8).
- `phpunit.db2.xml`: `DB_CONNECTION` `db2` stays the default but is no longer forced, so `DB_CONNECTION=db2_luw` selects LUW; a new forced `DB2_TEST_RUN=1`. `TestEnvironmentGuard` refuses a run with `DB2_TEST_RUN=1` whose default connection is not a Db2 driver, with a message naming the connection: without force, a shell `DB_CONNECTION=mysql` would otherwise send `RefreshDatabase` to that database.

- [x] **Step 1: Write the failing tests**
  - `isLuw` true for `db2_expressc_odbc`, false for both IBM i drivers and for `oracle`.
  - `it('refuses a db2 test run on a non-Db2 connection')`: `DB2_TEST_RUN=1` with default connection driver `mysql` throws; with `db2_expressc_odbc` passes; without `DB2_TEST_RUN` nothing changes.
- [x] **Step 2: Run and see them fail.**
- [x] **Step 3: Implement**; `composer update easi-power/laravel-db2` picks the new `laraplate` head; document `DB2_LUW_ODBC_DRIVER` in `.env.example` (commented, existing style) and in the Core README env table: optional, ignored by the `ibm-db2` `pdo_odbc` build, needed only through unixODBC with an `ODBC64` `libdb2o.so`.
- [x] **Step 4: Run** the two test files and `composer test:type-coverage`.
- [x] **Step 5: Commit** (Core and root, separate branches and pull requests).

### Task 6: Single-event triggers and `live_key` unique indexes on Db2

**Files:**
- Modify: `Modules/Core/app/Helpers/MigrateUtils.php` (`createDb2Trigger`, `createBooleanTriggers`, `dropBooleanTriggers`, `createDb2LiveUniqueIndex`), `Modules/Core/database/migrations/2024_03_15_224941_create_permission_tables.php`, `Modules/CMS/app/Models/Translations/TagTranslation.php` (its Db2-only `@property $is_live` becomes `@property int $live_key`)
- Test: `Modules/Core/tests/Integration/Helpers/MigrateUtilsDb2Test.php`, `Modules/Core/tests/Integration/Migrations/CoreMigrationsDb2Test.php` (both run on `db2_ibmi_odbc` and `db2_expressc_odbc` through a dataset)

**Interfaces:**
- Produces: every Db2 `BEFORE INSERT OR UPDATE` trigger becomes two, named `<table>_<column>_insert_trigger` and `<table>_<column>_update_trigger` (permission name parsing: `<permissions>_name_parts_insert_trigger` / `_update_trigger`), same body; drops remove both and tolerate a missing one as today (`isDb2UndefinedObject`). `liveUniqueIndex` on Db2: column `live_key BIGINT NOT NULL DEFAULT 0` with comment `0 on a live row, the row id on a deleted one, for unique keys over live rows`, kept by the two triggers with `CASE WHEN N.deleted_at IS NULL THEN 0 ELSE N.id END` (identifiers wrapped), and `CREATE UNIQUE INDEX <name> ON <table> (<columns>, live_key)`. `is_live` disappears from Db2.

- [x] **Step 1: Update the tests first**
  - The pinned `INSERT OR UPDATE` strings become pairs: `NO CASCADE BEFORE INSERT ON widgets` and `NO CASCADE BEFORE UPDATE ON widgets`, each `REFERENCING NEW AS N FOR EACH ROW SET N.is_deleted = ...`; no statement contains `INSERT OR UPDATE`.
  - `liveUniqueIndex` on both drivers: `CREATE UNIQUE INDEX widgets_live_unique ON widgets (code, tenant_id, live_key)`; no `WHERE NOT NULL`, no `EXCLUDE NULL KEYS`; the trigger body contains `THEN 0 ELSE N.id END`.
  - Permission migration: two triggers, each with `BEGIN ATOMIC ... SIGNAL SQLSTATE '75001'`.
- [x] **Step 2: Run and see them fail** (`vendor/bin/pest Modules/Core/tests/Integration/Helpers/MigrateUtilsDb2Test.php Modules/Core/tests/Integration/Migrations/CoreMigrationsDb2Test.php`).
- [x] **Step 3: Implement.**
- [x] **Step 4: Run** the Core and CMS suites touched (`vendor/bin/pest Modules/Core/tests Modules/CMS/tests --parallel`), `composer test:type-coverage`, `vendor/bin/pint --dirty`.
- [x] **Step 5: Commit** (Core and CMS branches).

### Task 7: Run against the container and fix what it finds

The container run is where LUW-only failures show up; the list cannot be written in advance. Each failure is fixed in the module that owns it, with a default-suite test on the SQL it builds, as in phase 1.

**Files:**
- Create: `tests/Feature/Db2/Db2LuwCatalogTest.php`, `Modules/CMS/tests/Feature/Db2/Db2LiveUniqueKeyTest.php`, `tests/Feature/Db2/Db2TruncateTest.php` (all `->group('db2')`, skipped unless the connection is LUW where they read `SYSCAT`)
- Modify: whatever the run shows, recorded under *Run log* below

- [x] **Step 1: Write the Review Focus tests**
  - `Db2LuwCatalogTest`: after `migrate:fresh`, `select count(*) from syscat.triggers where trigschema = ? and valid <> 'Y'` is 0, and no table outside the migrations exists.
  - `Db2LiveUniqueKeyTest`: create, soft-delete, create, soft-delete a `TagTranslation` with the same `locale` and `slug`: both deleted rows exist; a second live one throws `UniqueConstraintViolationException`; restoring a deleted one while a live one exists throws too.
  - `Db2TruncateTest`: inside `DB::transaction`, an insert then `truncate()` throws `QueryException` with SQLSTATE `25001`.
- [x] **Step 2: Start the container** with a generated password kept outside the repository: `docker run -d --name laraplate-db2 --privileged -p 127.0.0.1:50000:50000 -e LICENSE=accept -e DB2INSTANCE=db2inst1 -e DB2INST1_PASSWORD=... -e DBNAME=LARAPLAT -e ARCHIVE_LOGS=false -e AUTOCONFIG=false icr.io/db2_community/db2:latest`, wait for `Setup has completed` in `docker logs`.
- [x] **Step 3: Run** with the `ibm-db2` `pdo_odbc` in place of the system one: build it once outside the repository (PHP source of the running version, `ext/pdo_odbc`, `phpize`, `./configure --with-pdo-odbc=ibm-db2,<clidriver>`, `make CFLAGS="-O2 -Wno-int-conversion"`), point `PHP_INI_SCAN_DIR` at a directory holding the system `conf.d` files except the one that loads `pdo_odbc` plus one `extension=<build>/modules/pdo_odbc.so`. Then `DB_CONNECTION=db2_luw DB_HOST=127.0.0.1 DB_DATABASE=LARAPLAT DB_USERNAME=db2inst1 DB_SCHEMA=LARAPLATE php artisan migrate:fresh --seed --database=db2_luw`, then `composer test:db2` with the same environment. No `ALLOW_REMOTE_TEST_DATABASE`: the host is local. Check that the system `ibm_db2` extension, linked to another `libdb2.so`, loads alongside; if it does not, leave it out of the scan directory.
- [x] **Step 4: Fix each failure** in its owning repository (fork topic branch if generic, Laraplate module branch otherwise), add its default-suite test, append one line per fix to *Run log*.
- [x] **Step 5: Repeat Step 3** until `migrate:fresh --seed` and `composer test:db2` are green; record the counts and the wall time in *Run log*.

#### Run log

| # | Symptom | Cause | Repository | Commit |
|---|---------|-------|------------|--------|
| 1 | `integrate_users_table`: SQL0193N on `add column username varchar(255) not null` | LUW refuses ADD COLUMN NOT NULL without DEFAULT, even on an empty table | fork `fix/luw-add-not-null` | `03e4952` (merge `32315b5`) |
| 2 | same migration: SQL0628N on `default current_timestamp not null with default` | fix 1 doubled the default a NOT NULL date/time/timestamp type already carries | fork `fix/luw-add-not-null` | `0600688` (merge `7e82f05`) |
| 3 | `create_templates_table`: SQL0542N on `unique(name, deleted_at)` | LUW refuses a unique constraint over a nullable column; only keys with a nullable column become unique indexes (an index cannot be an FK parent, SQL0573N); `dropUnique` reads SYSCAT.TABCONST | fork `fix/luw-unique-nullable` | `62610ba` (merge `ad9e23d`) |
| 4 | `create_taxonomies_table`: SQL20255N on a self-referencing `on delete set null` | first handled with `no action` on LUW only; replaced by row 8 after the user's decision of 2026-12-16 | - | dropped in the rebase |
| 5 | `change_record_origins_source_updated_at_to_datetime`: `->change()` unsupported | the Db2 grammar cannot modify columns; pre-stable rule folds it into the create migration | Core | `02b2afc9` |
| 6 | seeding: SQLSTATE 01003 "Null values were eliminated" | pdo_odbc raises SQL_SUCCESS_WITH_INFO as an exception; `IgnoreWarnings=1` in the DSN | fork `fix/luw-ignore-warnings` | `ed392d9`, README `2c6a12e` (merge `e644727`) |
| 7 | `MovementPostingServiceTest`: SQL0803N on `erp_movements` | fix 3 turned `nullable()->unique()` into a unique index, and LUW counts nulls as equal | fork `fix/luw-unique-nullable` | `8ad1259`, docs `a5b64e2` (merges `50d70cd`, `c5ed5ec`) |
| 8 | `migrate:fresh`: SQL20255N on `core_taxonomies` and `cms_comments` parents, SQL20254N on `mes_machine_sources.active_config_id` | LUW refuses those SET NULL keys; the driver emulates them: key `NOT ENFORCED` plus AFTER DELETE, INSERT and UPDATE triggers, SQLSTATE `7F503` on an orphan | fork `feat/luw-set-null-emulation` | `41fff9c`, `3d304ef` (merge `a8c30ce`) |
| 9 | seeding: SQL0907N on a MERGE into `core_settings` | AFTER `is_deleted` triggers modify the MERGE target; LUW now uses `NO CASCADE BEFORE INSERT` and `BEFORE UPDATE OF deleted_at`, accepted on tables reached through two SET NULL keys | Core | `0075cb75`, `a168f520` |
| 10 | Shop `ProductStoredPropertyFilterTest`: CLI0114E binding a datetime to a DATE column | `date` casts stored `Y-m-d H:i:s`; now `Y-m-d` on every driver | Core | `5a608660` |
| 11 | same test: ids `'3'` vs `3` | Product has `$incrementing = false`, and pdo_odbc returns strings | Shop | `e07e69e` |
| 12 | ERP `MovementPostingServiceTest`: chart of accounts role not found | LUW reads a double-quoted JSON path member as a name with the quotes; keys are emitted bare | fork `fix/luw-json-path-keys` | `4877511` (merge `8868edd`) |
| 13 | CMS `CategoryTest`: saved category not found | `TIMESTAMP(6) DEFAULT CURRENT TIMESTAMP` against `now()` bound at the second made a fresh row "not yet valid"; LUW timestamps take the blueprint precision | fork `fix/luw-timestamp-precision` | `6ae548c` (merge `3946a9a`) |
| 14 | CMS `CategoryTest` ancestors: `order_column` `'3'` vs `3` | Taxonomy cast a missing `order` column | Core, CMS test | `3f2357c6`, `7256f3b` |
| 15 | ERP `MovementPostingServiceTest`: `posted_journal_entry_id` `'1'` vs `1` | uncast integer keys | ERP | `6fe2c2f` |
| 16 | review: the emulation had no live test, and a fork test used a non-fixture table | `Db2SetNullForeignKeyTest` (null on delete, `7F503` on orphan, catalog state); fork test moved to `customers.referrer_id` | Core, fork `fix/set-null-tests-generic-tables` | `47694993`; `0657a9b` (merge `f0335c4`) |

Counts and times (final code, container DB2 12.1.6):

- `migrate:fresh --seed --database=db2_luw`: 206 migrations and seeders, 9 min 03 s.
- `composer test:db2`: run 1 79 passed / 14 failed (46 min 08 s); run 2 90 / 3 (48 min 03 s); run 3 93 passed / 0 failed, 245 assertions, 51 min 50 s. `Db2SetNullForeignKeyTest` added after it: 3 passed on LUW.
- Fork suite: 269 passed. Type coverage 100 %.
- Default SQLite suites are not green, for reasons already on `master` (ERP 3, CMS 34, Core 3, root 1 failures; the AI suite does not start). Not caused by this plan.

### Task 8: CI job on the Db2 Community Edition container

**Files:**
- Create: `.github/workflows/db2-luw.yml`

**Interfaces:**
- Consumes: the `db2_luw` connection (Task 5), `composer test:db2`.

- [x] **Step 1: Write the workflow**: on `pull_request` and `push` to `master`; `ubuntu-latest`; checkout with `submodules: recursive`; `shivammathur/setup-php` pinned by SHA as in `laravel.yml`, PHP `8.5`, extensions without `pdo_odbc` (`:pdo_odbc` if the action enables it by default); download and unpack `https://public.dhe.ibm.com/ibmdl/export/pub/software/data/db2/drivers/odbc_cli/linuxx64_odbc_cli.tar.gz` to `$RUNNER_TEMP/clidriver` (confirm the URL answers 200 before committing; if it does not, stop and tell the user); build `pdo_odbc` from the `php-src` tag matching `php -r 'echo PHP_VERSION;'` (sparse checkout of `ext/pdo_odbc`) with `--with-pdo-odbc=ibm-db2,$RUNNER_TEMP/clidriver` and `CFLAGS=-O2 -Wno-int-conversion`, enable it through an ini in the scan directory and assert `php -m` lists `PDO_ODBC`; `docker run` the container as in Task 7 with a password from `openssl rand -hex 16`, masked with `::add-mask::`; wait for `Setup has completed` with a 10-minute ceiling that prints `docker logs` and fails on timeout; `composer install`; `migrate:fresh --seed --database=db2_luw`; `composer test:db2`. Environment as in Task 7 Step 3, no `DB2_LUW_ODBC_DRIVER`.
- [-] **Step 2: Push the branch and watch the run** (not done: GitHub Actions is disabled on the getlaraplate/laraplate repository, so the workflow has not run); record its total time and the Db2 setup time under *Run log*. Green is the gate; red goes back to Task 7 Step 4.
- [x] **Step 3: Commit** `ci: run the db2 group on Db2 LUW in the Community Edition container` (root pull request).

### Task 9: Documentation and closure

**Files:**
- Modify: `Modules/Core/README.md` (the Db2 section: LUW variant, `db2_luw` connection, driver install from IBM's public CLI tarball and the `ibm-db2` `pdo_odbc` build with its `PHP_INI_SCAN_DIR` setup, why not unixODBC or `pdo_ibm`, Docker one-liner for development, the `truncate` limit, the NULL-equal unique keys), `Modules/Core/docs/rag/MODULE.md` (Db2 section: `live_key`, single-event triggers, LUW introspection), `docs/superpowers/specs/2026-07-09-database-guidelines-design.md` and `.cursor/rules/09-database-guidelines.mdc` (`live_key` replaces `CREATE UNIQUE WHERE NOT NULL INDEX` and `is_live`; LUW column where the tables split by variant), `docs/superpowers/plans/INDEX.md`, this plan
- Test: `tests/Unit/ClosedPlansPointToDocumentationTest.php`, `php scripts/plan-status.php`

- [x] **Step 1: Write the docs** listed above; every statement checked against the code and the run log.
- [x] **Step 2: Close the plan**: `status: completed`, `## Delivery status (date): ...` with divergences and a `**Documented in:**` line naming the two Core docs; tick or `- [-]` every box with its reason.
- [x] **Step 3: Run** `vendor/bin/pest tests/Unit/ClosedPlansPointToDocumentationTest.php` and `php scripts/plan-status.php --open`; the plan is no longer listed.
- [-] **Step 4: Ask the user** (questions to the user, asked in the session on 2026-12-17; outside the repository) about the release (Core, CMS, application; `scripts/version.sh <target> --dry-run` first), about upstream pull requests for the four fork branches (text shown first), and about the public claim.

## Delivery status (2026-12-17): delivered and gated locally; the CI job has never run

The work shipped on branches `feat/db2-luw`: pull requests getlaraplate/laraplate#139, laracore#120, laracms#49, larames#16, laraerp#15 and larashop#19. The modules merge first, then the application's submodule pointers. The fork `swolley/laravel-db2` carries the driver work on its `laraplate` branch at f0335c4.

Gate, run locally on the Db2 12.1.6 Community Edition container: `migrate:fresh --seed` ran 206 migrations (9 min 03 s); `composer test:db2` passed 93 tests with 0 failures (51 min 50 s); `Db2SetNullForeignKeyTest` passed 3 tests.

Divergences from the plan:

1. Task 8 Step 2 was not done. GitHub Actions is disabled on the getlaraplate/laraplate repository, so `db2-luw.yml` exists but has never run. Db2 for LUW stays "Experimental" in the documentation until a CI run is green.
2. `ON DELETE SET NULL` keys that LUW refuses are emulated in the fork driver (NOT ENFORCED foreign key plus triggers raising SQLSTATE 7F503), by the user's decision of 2026-12-16, instead of the plan's untouched foreign keys. An interim `no action` helper was built and then removed.
3. The LUW `is_deleted` triggers are `NO CASCADE BEFORE INSERT` and `BEFORE UPDATE OF deleted_at`, not AFTER triggers: AFTER triggers broke `MERGE` (SQL0907N).
4. ERP and Shop needed integer casts because `pdo_odbc` returns strings, and got their own branches. Core date casts now store `Y-m-d` on every driver.
5. No upstream pull requests were opened for the fork's LUW branches; that is the user's call and is pending.
6. Known open limits: `whereJsonContains` and `whereJsonLength` on LUW. The default SQLite suites already had failures on `master`, unrelated to this plan.

**Documented in:** `Modules/Core/README.md` (*IBM Db2 for LUW*), `Modules/Core/docs/rag/MODULE.md` (*IBM Db2 for LUW*), `docs/superpowers/specs/2026-07-09-database-guidelines-design.md`.
