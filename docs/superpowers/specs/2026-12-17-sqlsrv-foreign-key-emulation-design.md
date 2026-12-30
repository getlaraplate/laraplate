# SQL Server foreign key emulation

**Status:** Approved 2026-12-17 (asked for by the maintainer after measuring the SQL Server schema; built 2026-12-17, see the plan's delivery status)

**Date:** 2026-12-17

## Problem

SQL Server refuses a foreign key with a cascading delete action (`cascade`, `set null`) that would reach a table by
two paths or close a cycle (error 1785): a key to its own table, the two columns of a closure table, a table reached
both directly and through another one. The Core schema grammar (`Modules\Core\Database\SqlServer\SqlServerSchemaGrammar`)
currently rewrites every such key to `no action`.

Measured on 2026-12-17 against the local MySQL copy of the same migrations: 76 of the 281 cascading keys
(21 `cascade`, 55 `set null`, 7 of them self-references) became `no action`, on 38 parent and 56 child tables. On
SQL Server deleting a user with assigned SAO tickets, a taxonomy with children or an AI conversation with its turns is
refused, where every other engine nulls or deletes the children. Whoever writes a model has to know it and detach the
children by hand: the fragility the maintainer refused for Db2 LUW, where the fix went into the driver.

No key of the schema has a cascading `on update`; only deletes need emulating.

## Decision

- **Only the keys SQL Server refuses are emulated** (maintainer's choice). A key SQL Server accepts stays a real
  cascading key. The grammar's existing path analysis decides which keys are refused: where it now writes
  `no action`, it emits the emulation instead. `restrict` stays a plain `no action` key, as today.
- **The emulation is the one the Db2 LUW fork uses** (`DB2ExpressCGrammar::compileSetNullEmulation()`), verified on the
  SQL Server 2025 container on 2026-12-17:
  1. the key is created with `no action` and then disabled (`nocheck constraint`), so it stays in the catalog and
     schema introspection still lists it;
  2. an `after delete` trigger on the parent deletes the child rows (`cascade`) or sets the key columns to null
     (`set null`), joining on `deleted`. It also runs when the parent rows are themselves deleted by a real cascade
     from further up (verified);
  3. an `after insert, update` trigger on the child refuses a row whose non-null key has no parent row, with a
     `throw` naming the key and the parent table.
- **One pair of triggers per key**, named from the key name, cut and hashed past 128 characters as the Db2 fork does.
  SQL Server allows several `after` triggers per table, so a parent with six emulated keys (`users`) gets six delete
  triggers and none has to be rebuilt when a later migration adds a key.
- **Dropping cleans up.** `dropForeign` drops the key's two triggers. Dropping a child table drops the delete triggers
  its emulated keys left on their parents, otherwise the next delete on the parent fails on a missing table.
  `migrate:fresh` drops every table and needs nothing more.
- **Re-enabling constraints keeps the emulation.** Laravel's `Schema::enableForeignKeyConstraints()` on SQL Server
  re-checks every key of every table, which would turn an emulated key back into an enforced `no action` key and
  make the parent delete fail with 547 before its trigger runs (verified on the container during the Task 2 review).
  The grammar's enable statement leaves the emulated keys disabled: a key is emulated when its `{key}_ck` trigger
  exists, whatever its current state.
- **The `version_sets` migration loses its SQL Server branch**: `reverted_from_set_id` goes back to `nullOnDelete()`
  on every driver and the grammar emulates it.
- `compileForeign()` returns a list of statements for an emulated key; Laravel's `Blueprint::toSql()` already merges
  arrays.
- **A trigger error never passes silently** (maintainer's decision). An error inside a trigger rolls back the whole
  transaction, not only the statement, and pdo_sqlsrv then opens a new one on the next statement without telling
  anyone. Measured on the container: inside a transaction, a valid insert, a savepoint, then an orphan refused by the
  child trigger. The valid insert was gone, `rollback transaction` to the savepoint failed (6401), and the statements
  that followed and the `commit` succeeded. A real key refuses the same orphan with 547 and leaves the transaction
  intact. A caller that catches the error and carries on would lose the earlier work and commit the rest. So:
  1. every error that leaves an emulation trigger carries one error number of ours (50000 or above). The check
     trigger throws it; the delete trigger catches what its own statements raise (a `no action` grandchild refusing
     an emulated cascade, for example) and rethrows it under that number, keeping the original message;
  2. the Core `SqlServerConnection` recognises that number on a query exception. When a Laravel transaction is open
     it marks the transaction as lost;
  3. while the transaction is marked lost, every statement and `commit` on the connection throws an explicit exception
     saying SQL Server rolled the transaction back, until the caller rolls back to level 0. Rolling back clears the
     mark. A savepoint rollback (a nested `DB::transaction` that failed) does not clear it, because the savepoint no
     longer exists.

## Approaches considered

1. **Emulate only the refused keys with a disabled key and triggers (chosen).** Same result as the other engines for
   every key, real cascades kept where SQL Server allows them, 76 keys to emulate today. Which key of a pair gets
   emulated depends on migration order; the behaviour does not.
2. **Emulate every cascading key on SQL Server.** Uniform and independent of order, but 281 keys on triggers instead
   of 76 for no difference in behaviour, and slower deletes.
3. **Keep `no action` and document it (today).** Nothing to build, but SQL Server behaves differently from every other
   engine and each model author has to remember it.
4. **`instead of delete` triggers on the parent, keys left enforced.** Orphans would get the ordinary 547 and the
   transaction would survive them. But SQL Server forbids such a trigger on a table that has a cascading key of its
   own (error 2113, verified on the container), which many parents here have, so the disabled-key emulation would
   still be needed for those. A table also takes one `instead of delete` trigger only, which would have to be
   regenerated from the catalog on every new key. More machinery for part of the cases; the connection guard above
   covers the transaction risk for all of them.

## Non-goals

- Cascading `on update`: no key uses it.
- `insertOrIgnoreUsing`, `insertOrIgnoreReturning` and the rest of the SQL Server runtime.
- `db:copy` support for SQL Server. It will have to disable these triggers while loading, like the other engines'.

## Anti-goals

- No behaviour that differs from MySQL for any key of the schema: a delete that nulls or deletes children elsewhere
  does the same on SQL Server.
- Nothing a model or migration author has to do or remember for SQL Server.
- No knowledge of any module's tables in the grammar: the decision comes from the keys being built and the catalog.

## Known limits

- A disabled key is not trusted by the query optimizer; the emulated keys give up the join elimination a trusted key
  allows.
- An error raised in a trigger rolls back the whole transaction, while a real key violation fails only the statement.
  The connection guard makes it loud instead of silent, but a caller that catches the violation cannot carry on in
  the same transaction on an emulated key: it has to roll back and start again.
- A self-referencing `cascade` (no key uses one today) would need the database option `recursive_triggers`, which is
  off by default. The grammar refuses such a key with a clear message rather than emulate it one level deep.
- Schema introspection reports an emulated key's delete rule as `no action`.

## Left to the builder

- Trigger names, the exact error number (one, 50000 or above) and the exception class the guard throws.
- Where the guard hooks into the connection, provided it sees every statement, `commit` and rollback.
- Whether the child check is one trigger per key or folds into the delete trigger's statement list.
- The tests: the compiled statements in the unit suite (as `SqlServerSchemaGrammarTest` does now), and a run of
  `migrate:fresh` on the local SQL Server container plus a delete per emulated action, recorded in the plan.
