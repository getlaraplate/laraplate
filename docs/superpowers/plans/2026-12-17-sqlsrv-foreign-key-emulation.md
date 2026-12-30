---
status: completed
module: core
created_on: 2026-12-17
---
# SQL Server Foreign Key Emulation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Goal:** On SQL Server, every cascading foreign key the server refuses (error 1785) deletes or nulls its children like on the other engines, through a disabled key plus triggers, and an error raised by those triggers can never be swallowed silently inside a transaction.

**Architecture:** `ForeignKeyEmulation` (new, in `Modules/Core/app/Database/SqlServer/`) builds the statements of one emulated key and the names of its triggers. `SqlServerSchemaGrammar` already decides which keys SQL Server would refuse; it now returns the emulation for them instead of `no action`, and drops the triggers when a key or a child table goes. `SqlServerConnection` gets the transaction guard: it recognises the emulation's error number and refuses every statement and `commit` until the caller rolls back to level 0.

**Tech Stack:** PHP 8.5, Laravel 13 (`laravel/framework` v13.46.0), Pest, SQL Server 2025 container `laraplate-sqlsrv`, pdo_sqlsrv 5.13.3. Module: `Core`.

**Spec:** `docs/superpowers/specs/2026-12-17-sqlsrv-foreign-key-emulation-design.md`.

**Where:** worktree `.claude/worktrees/db-copy`, app branch `feat/sqlsrv-migrations`, Core submodule branch `feat/sqlsrv-migrations` (on top of `836d2d52`, insertOrIgnore).

## Global Constraints

- Only the keys SQL Server refuses are emulated; a key it accepts stays a real cascading key. `restrict` stays a plain `no action` key.
- Emulated key: created `no action`, then `alter table … nocheck constraint …`; an `after delete` trigger on the parent (`cascade` deletes, `set null` updates, joining on `deleted`); an `after insert, update` trigger on the child refusing a non-null key with no parent row.
- One pair of triggers per key, named from the key name: `{key}_ad` on the parent, `{key}_ck` on the child; a name over 128 characters is cut and given `_` plus the first 8 hex characters of `sha1(strtoupper($key))`, as `DB2ExpressCGrammar::setNullEmulationTriggerNames()` does.
- One error number for everything that leaves an emulation trigger: `ForeignKeyEmulation::ERROR_NUMBER = 50547`. The delete trigger catches what its own statements raise and rethrows it with that number and the original message.
- A self-referencing `cascade` is refused at compile time with a `LogicException` naming the key and saying it would need `recursive_triggers`. Self-referencing `set null` is emulated.
- Only delete actions are emulated: no key uses a cascading `on update`.
- Every PHP file starts with `declare(strict_types=1);`; explicit types, closure parameters included; braces everywhere; `final` like the sibling classes; `#[Override]` on overrides; type coverage stays at 100% (`composer test:type-coverage`), never widened to `mixed`.
- Run Pint from the laraplate root (the worktree root) on explicit files (`.ai/rules/modules.md`).
- Tests live in `Modules/Core/tests`, run on SQLite or with mocked connections; nothing in the suite needs the container. Container runs are verification steps, recorded in this plan.
- Commit with `-c user.name=swolley -c user.email=myentity@inwind.it`, no `Co-Authored-By` trailer. Nothing is pushed without the maintainer's go.

## Review Focus

1. A parent whose rows are deleted by a real cascade from further up: its emulation trigger must still run (verified once on the container; Task 4 checks it on the real schema).
2. A nested `DB::transaction` whose inner closure hits an emulation error: the inner rollback must not try the savepoint, which no longer exists (error 6401), and the outer transaction must then refuse its next statement (Task 3 test).
3. Two emulated keys from the same child to the same parent (a closure table, `cms_relatables`): two distinct trigger pairs, no name clash (Task 1 test).
4. Dropping a child table whose emulated key's delete trigger lives on the parent: the parent trigger goes too, or the next parent delete fails on a missing table (Task 2 test, Task 4 run).
5. A key name long enough to push a trigger name past 128 characters (Task 1 test).

---

## Task 1: Emulated keys in the schema grammar

**Files:**
- Create: `Modules/Core/app/Database/SqlServer/ForeignKeyEmulation.php`
- Modify: `Modules/Core/app/Database/SqlServer/SqlServerSchemaGrammar.php`
- Modify: `Modules/Core/database/migrations/2019_05_31_042933_create_version_sets_table.php`
- Test: `Modules/Core/tests/Unit/Database/SqlServer/SqlServerSchemaGrammarTest.php`

**Interfaces:**
- Produces: `final class ForeignKeyEmulation` with `public const int ERROR_NUMBER = 50547;`, `public static function triggerNames(string $foreign_key): array{delete: string, check: string}`, `public static function statements(SqlServerGrammar $grammar, Blueprint $blueprint, Fluent $command, string $action): list<string>` (`$action` is `cascade` or `set null`; the first statement is the key itself, compiled with `no action`).
- Produces: `SqlServerSchemaGrammar::compileForeign(Blueprint, Fluent): string|list<string>`.

- [x] **Step 1: Rewrite the tests that expect `no action` for a refused key, and add the new ones**

In `SqlServerSchemaGrammarTest.php` the helper keeps filtering statements; widen its filter so it also returns trigger and `nocheck` statements (`str_contains($sql, 'foreign key') || str_contains($sql, 'trigger') || str_contains($sql, 'nocheck')`). Tests:

```php
it('emulates a set null key to its own table', function (): void {
    $sql = sqlserverForeignKeys([], static fn (Blueprint $table) => $table->foreign('parent_id', 'child_parent_FK')->references('id')->on('child')->nullOnDelete());

    expect($sql[0])->toContain('on delete no action')
        ->and($sql[1])->toBe('alter table "child" nocheck constraint "child_parent_FK"')
        ->and($sql[2])->toContain('create trigger "child_parent_FK_ad" on "child" after delete')
        ->and($sql[2])->toContain('set "parent_id" = null')
        ->and($sql[2])->toContain('throw 50547')
        ->and($sql[3])->toContain('create trigger "child_parent_FK_ck" on "child" after insert, update')
        ->and($sql[3])->toContain('throw 50547');
});

it('emulates the second cascade of a closure table with its own trigger names', function (): void {
    // ancestor_id keeps a real cascade, descendant_id is emulated: delete from "nodes_closure" joined on "descendant_id".
});

it('emulates a cascade that would reach the table by a second path', function (): void {
    // the existing "two paths" case: expect 4 statements, the delete trigger contains 'delete' and 'join deleted'.
});

it('refuses a self-referencing cascade', function (): void {
    expect(fn () => sqlserverForeignKeys([], static fn (Blueprint $table) => $table->foreign('parent_id')->references('id')->on('child')->cascadeOnDelete()))
        ->toThrow(LogicException::class, 'recursive_triggers');
});

it('cuts and hashes trigger names past 128 characters', function (): void {
    $key = str_repeat('k', 130);
    $names = ForeignKeyEmulation::triggerNames($key);

    expect(mb_strlen($names['delete']))->toBeLessThanOrEqual(128)
        ->and($names['delete'])->toEndWith('_ad')
        ->and($names['delete'])->not->toBe(ForeignKeyEmulation::triggerNames(str_repeat('k', 129) . 'x')['delete']);
});
```

Keep unchanged: `writes restrict as no action`, `keeps cascade and set null on a key that creates no second path`, `keeps the first cascade of a closure table`. Quote style (`"…"` or `[…]`) follows what the grammar's `wrap()` returns with the mocked connection; adjust the literals to it, not the code.

- [x] **Step 2: Run them and see the new ones fail**

Run: `php artisan test --compact Modules/Core/tests/Unit/Database/SqlServer/SqlServerSchemaGrammarTest.php`
Expected: the five new tests FAIL (class `ForeignKeyEmulation` missing, `no action` single statement).

- [x] **Step 3: Implement `ForeignKeyEmulation` and use it from `compileForeign()`**

`compileForeign()` keeps its path analysis; where it now writes `no action` for a cascading action it records the refused action instead, then returns `ForeignKeyEmulation::statements(...)` when one was recorded (a refused `on update` cannot happen: no key uses one; throw `LogicException` if it does). A self-referencing `cascade` throws before anything is compiled. The child check trigger joins `inserted` to the parent with `not exists` over all key columns, skipping rows whose key columns are null. The delete trigger body is `set nocount on; begin try <delete or update joined on deleted>; end try begin catch declare @message nvarchar(2048) = error_message(); throw 50547, @message, 1; end catch`. Update the class docblock: refused keys are emulated, not downgraded.

- [x] **Step 4: Drop the SQL Server branch of the version sets migration**

`reverted_from_set_id` goes back to `->nullOnDelete()` on every driver; remove the branch and its comment.

- [x] **Step 5: Run the tests, Pint, commit**

Run: `php artisan test --compact Modules/Core/tests/Unit/Database/SqlServer` — Expected: all PASS.
Run: `vendor/bin/pint --format agent` on the four files.
Commit in `Modules/Core`: `feat(core): emulate on SQL Server the cascading keys it refuses`.

## Task 2: Drop the triggers with their key or their child table

**Files:**
- Modify: `Modules/Core/app/Database/SqlServer/SqlServerSchemaGrammar.php`
- Test: `Modules/Core/tests/Unit/Database/SqlServer/SqlServerSchemaGrammarTest.php`

**Interfaces:**
- Consumes: `ForeignKeyEmulation::triggerNames()` (Task 1).
- Produces: overrides `compileDropForeign(Blueprint, Fluent): list<string>`, `compileDrop(Blueprint, Fluent): list<string>`, `compileDropIfExists(Blueprint, Fluent): list<string>`.

- [x] **Step 1: Write the failing tests**

```php
it('drops the two triggers of a foreign key it drops', function (): void {
    // dropForeign('child_parent_FK'): statements contain 'drop trigger if exists "child_parent_FK_ad"',
    // 'drop trigger if exists "child_parent_FK_ck"', then Laravel's own drop constraint statement.
});

it('drops the parent triggers of the emulated keys of a table it drops', function (): void {
    // the mocked connection's select for disabled keys of "child" returns [['name' => 'child_parent_FK']];
    // Schema drop('child') and dropIfExists('child'): 'drop trigger if exists "child_parent_FK_ad"' comes before the table drop.
});
```

`drop trigger if exists` drops nothing for a key that was never emulated, so `compileDropForeign` does not need the catalog. `compileDrop`/`compileDropIfExists` read the disabled keys of the table from `sys.foreign_keys where parent_object_id = object_id(?) and is_disabled = 1`.

- [x] **Step 2: Run and see them fail**

Run: `php artisan test --compact Modules/Core/tests/Unit/Database/SqlServer/SqlServerSchemaGrammarTest.php` — Expected: the two new tests FAIL.

- [x] **Step 3: Implement the three overrides**

Each returns the trigger drops followed by the parent's statements.

- [x] **Step 4: Run, Pint, commit**

Run the grammar tests — Expected: PASS. Pint on the two files. Commit: `feat(core): drop the SQL Server emulation triggers with their key or table`.

## Task 2b: Keep emulated keys disabled when constraints are re-enabled

Added 2026-12-17 after the Task 2 review found that `Schema::enableForeignKeyConstraints()` re-enables the emulated keys.

**Files:**
- Modify: `Modules/Core/app/Database/SqlServer/SqlServerSchemaGrammar.php`
- Test: `Modules/Core/tests/Unit/Database/SqlServer/SqlServerSchemaGrammarTest.php`

**Interfaces:**
- Consumes: `ForeignKeyEmulation::triggerNames()` (Task 1).
- Produces: override `compileEnableForeignKeyConstraints(): string`, one batch: Laravel's statement, then `alter table <child> nocheck constraint <key>` for every key whose `{key}_ck` trigger exists.

- [x] **Step 1: Write the failing tests**

```php
it('re-enables the constraints but leaves the emulated keys disabled', function (): void {
    // the mocked catalog lists keys child_parent_FK (with trigger child_parent_FK_ck) and other_FK (no trigger):
    // the compiled batch starts with Laravel's enable statement and then disables child_parent_FK only.
});

it('re-enables the constraints unchanged when no key is emulated', function (): void {
    // no emulation triggers: the statement equals Laravel's own.
});
```

Also from the Task 2 review: the child-table cleanup (`compileDrop`, `compileDropIfExists`) reads every key of the table, not only disabled ones (`drop trigger if exists` is a no-op for a key never emulated), and a test pins the table name bound to that catalog query.

- [x] **Step 2: Run and see them fail**

Run: `php artisan test --compact Modules/Core/tests/Unit/Database/SqlServer/SqlServerSchemaGrammarTest.php` — Expected: the new tests FAIL.

- [x] **Step 3: Implement**

One catalog read of every foreign key with its table (`sys.foreign_keys`) and of every trigger name (`sys.triggers`); match in PHP with `ForeignKeyEmulation::triggerNames()`.

- [x] **Step 4: Run, Pint, commit**

Run the SqlServer unit tests — Expected: PASS. Pint on the two files. Commit: `fix(core): keep the SQL Server emulated keys disabled when constraints are re-enabled`.

## Task 3: The transaction guard on the connection

**Files:**
- Create: `Modules/Core/app/Exceptions/SqlServerTransactionLostException.php`
- Modify: `Modules/Core/app/Database/SqlServer/SqlServerConnection.php`
- Test: `Modules/Core/tests/Unit/Database/SqlServer/SqlServerTransactionGuardTest.php`

**Interfaces:**
- Consumes: `ForeignKeyEmulation::ERROR_NUMBER` (Task 1).
- Produces: `final class SqlServerTransactionLostException extends RuntimeException`; `SqlServerConnection` overrides `run()`, `commit()` and `performRollBack()`, with a private `bool $transactionLost`.

- [x] **Step 1: Write the failing tests**

Build the connection on a Mockery `PDO`: `prepare()` throws a `PDOException` whose `errorInfo` is `['42000', 50547, 'Foreign key child_parent_FK: no parent row in parent']` for the failing statement and returns a statement mock otherwise; `beginTransaction()`, `inTransaction()`, `rollBack()`, `exec()` are expected as each test needs.

```php
it('marks the transaction lost on an emulation error and refuses the next statement and the commit', function (): void {
    // beginTransaction(); statement throws QueryException (50547); next statement throws SqlServerTransactionLostException;
    // commit() throws SqlServerTransactionLostException.
});

it('clears the mark when the caller rolls back to level 0', function (): void {
    // after rollBack(), a new beginTransaction() + statement runs.
});

it('skips the savepoint rollback of a nested transaction and keeps the mark', function (): void {
    // DB::transaction inside DB::transaction, inner throws the 50547 QueryException:
    // PDO::exec('rollback transaction trans2') is never called; the outer's next statement throws SqlServerTransactionLostException.
});

it('lets an emulation error outside a transaction through without marking anything', function (): void {
    // level 0: the QueryException propagates, the next statement runs.
});

it('ignores other error numbers', function (): void {
    // 547 inside a transaction: the next statement runs.
});
```

- [x] **Step 2: Run and see them fail**

Run: `php artisan test --compact Modules/Core/tests/Unit/Database/SqlServer/SqlServerTransactionGuardTest.php` — Expected: FAIL.

- [x] **Step 3: Implement the guard**

`run()` throws `SqlServerTransactionLostException` before running when the mark is set and `transactionLevel() > 0`; it catches `QueryException` whose `errorInfo[1]` is `ForeignKeyEmulation::ERROR_NUMBER`, sets the mark when `transactionLevel() > 0`, and rethrows. `commit()` throws when marked. `performRollBack(int $toLevel)` clears the mark and calls the parent for level 0; for a level above 0 while marked it does nothing (the savepoint is gone). Exception message: `SQL Server rolled the transaction back after an error in a foreign key emulation trigger; roll back and start again.`

- [x] **Step 4: Run, type coverage, Pint, commit**

Run the guard and grammar tests — Expected: PASS. Run `XDEBUG_MODE=off php -d memory_limit=4G vendor/bin/pest --type-coverage --min=100` — Expected: `Total: 100.0 %`. Pint on the three files. Commit: `feat(core): refuse a SQL Server transaction an emulation trigger rolled back`.

## Task 4: Verification on the container

**Files:** none committed besides this plan; scripts stay in the session scratchpad.

- [x] **Step 1: Rebuild the schema**

With the container connection exported (`DB_CONNECTION=sqlsrv`, host `127.0.0.1`, port 1433, database `laraplate`, credentials from the environment, `trust_server_certificate=true`), from the worktree: `php artisan migrate:fresh`. Expected: exit 0.

- [x] **Step 2: Compare with MySQL**

Compare `sys.foreign_keys` with `information_schema.REFERENTIAL_CONSTRAINTS` of the local MySQL by key name. Expected: 436 keys on both; every MySQL `CASCADE`/`SET NULL` key is either a real cascading key on SQL Server or a disabled key with both triggers present (76 disabled, 152 emulation triggers); no `CASCADE`/`SET NULL` key is a plain enforced `no action`.

- [x] **Step 3: Exercise each emulated action on the real schema**

In one script, each case in a transaction rolled back at the end:
- `set null` to the same table: a `core_taxonomies` child of a deleted parent gets `parent_id` null.
- `cascade` on a closure table: deleting a taxonomy deletes its `core_taxonomies_closure` rows on both columns.
- `cascade` across tables: deleting an `ai_conversations` row deletes its `ai_assistant_turns`.
- a cascade reaching a parent through a real cascade from further up (Review Focus 1).
- an orphan insert into an emulated child is refused with 50547, and the next statement in the same Laravel transaction throws `SqlServerTransactionLostException`; after `rollBack()` the connection works again.
- `Schema::drop` of a child table with an emulated key leaves no trigger on its parent; then `migrate:fresh` again.

Record the outcome of each case under this step.

**Results (2026-12-17, SQL Server 2025 container, Core 7cf58e11):**
- `migrate:fresh` exit 0.
- 436 keys on SQL Server and MySQL, none missing. Of the 281 MySQL `CASCADE`/`SET NULL` keys: 205 real cascading keys, 76 disabled keys with both `_ad` and `_ck` triggers, 0 plain `no action`. The 155 `RESTRICT` keys are enabled `no action`. 156 triggers: the 152 of the emulation plus 4 of the presets migration.
- Every case passed: `set null` on `core_taxonomies.parent_id`; closure rows deleted on both columns; `ai_conversations` to turns to proposals; a `users` delete reaching emulated children through a real cascade; an orphan insert refused with 50547, then `SqlServerTransactionLostException` on the next statement, the connection usable after `rollBack()`; after `disableForeignKeyConstraints()`/`enableForeignKeyConstraints()` 76 keys disabled again and the cases still pass; after `Schema::drop('ai_write_proposals')` no trigger of it is left on its parents. The Task 3 review also ran the guard live (manual, nested and swallowed errors).
- One emulated key references a column that is not an identity: `ai_write_proposals_turn_id_FK` to `ai_assistant_turns.id` (`uniqueidentifier`). Updating that id could orphan proposals; recorded as a known limit.
- Core unit suite (SQLite): 858 passed.
- Found outside this plan: (1) on a freshly migrated SQL Server database, `ModuleDatabaseActivator::syncModules()` runs `insertOrIgnore` before `CoreServiceProvider` registers the Core connection, so the first boot fails; (2) the presets migration's SQL Server triggers omit the `NOT NULL` `is_deleted` column, so inserts into `core_presets` and `core_presettables` fail. Neither is part of the key emulation.


## Task 5: Documentation and closing

**Files:**
- Modify: `Modules/Core/README.md` (the `### Microsoft SQL Server` section)
- Modify: `docs/superpowers/plans/2026-12-17-sqlsrv-foreign-key-emulation.md`, `docs/superpowers/plans/INDEX.md`

- [x] **Step 1: Rewrite the SQL Server section of the Core README**

Replace the bullet that says refused cascades become `no action` and that the code must detach children: refused cascading keys are emulated (disabled key, `{key}_ad` and `{key}_ck` triggers, error 50547), the guard and `SqlServerTransactionLostException`, the limits of the spec's "Known limits" in one line each, and that `db:copy` will have to disable these triggers.

- [x] **Step 2: Close the plan**

`status: completed` in the front matter and `## Delivery status (date): ...` with `**Documented in:** Modules/Core/README.md (Microsoft SQL Server)`; every box resolved. Commit the README in `Modules/Core` and the plan in the app repository.

## Delivery status (2026-12-17): delivered

Tasks 1 to 5 shipped on the Core branch `feat/sqlsrv-migrations` (commits `55623e87` to `aaee8fb9`), with Task 2b added during execution after a review found that `Schema::enableForeignKeyConstraints()` re-enabled the emulated keys. The container verification is recorded under Task 4.

Divergences from the plan, all from the final whole-branch review:

- Task 3 also overrides `beginTransaction()` and `transaction()`: Laravel's `DB::transaction()` commits through PDO directly, so a closure that swallowed the trigger error committed a transaction SQL Server had already rolled back. The guard now refuses at the end of the callback, which goes through Laravel's rollback.
- Renaming a table or a column an emulated key depends on is refused at migration time (`LogicException`): the trigger bodies name them as text.
- An emulated key with a cascading `on update` is refused instead of compiling a real `on update cascade` on a disabled key.
- Both triggers read with `readcommittedlock`, so the emulation holds under `READ_COMMITTED_SNAPSHOT` and `SNAPSHOT`: verified on a scratch database, a concurrent child insert and parent delete block each other in both orders; without the hints one orphan was committed.
- The documentation also went to Core's RAG module doc, not only the README.

Parked: dropping and re-adding the same key in one blueprint compiles against the old catalog and may emulate a key that could have been real; behaviour is identical and no migration does it.

Found outside this plan and left open: on a freshly migrated SQL Server database `ModuleDatabaseActivator::syncModules()` runs `insertOrIgnore` before Core registers its connection, so the first boot fails; the presets migration's SQL Server triggers omit the `NOT NULL` `is_deleted` column.

### Ported on 2026-12-30

The commits above were made after laracore#123 had merged and never reached `master`. They were ported to the `Laraplate\Core` namespace on the Core branch `feat/sqlsrv-key-emulation`. What changed in the port:

- `836d2d52` (`insertOrIgnore` on SQL Server) was left out: `InsertIfMissing` covers it on `master`.
- Both problems listed as left open are solved on `master`: a missing module row is written with `InsertIfMissing`, and `is_deleted` is a persisted computed column.
- `compileDropForeign()`, `compileDrop()` and `compileDropIfExists()` return one batch instead of a list of statements, as their Laravel signature says. An error in the last statement of the batch still reaches the caller (checked on the container).
- `CascadingKeysEnginesTest` (group `engines`) runs the behaviour on every engine.
- `db:copy`, which reached SQL Server on the same day, works with the emulation: a copy from a seeded SQLite database left the 76 emulated keys disabled, every trigger enabled and no orphan.

The schema of 2026-12-30 has the same count: 281 cascading keys, 205 real and 76 emulated.

**Documented in:** `Modules/Core/README.md` (*Microsoft SQL Server*), `Modules/Core/docs/rag/MODULE.md` (*Microsoft SQL Server*).
