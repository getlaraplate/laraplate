---
status: completed
module: core
created_on: 2026-12-14
---
# Row Abilities in List Responses Implementation Plan

> **For agentic workers:** execute task by task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Goal:** A list request can ask which rows of the page the caller may update or delete, and the answer costs at most two queries by key, only when asked.

**Architecture:** An opt-in `abilities` option of the list request. After the page is read, `CrudService` asks the row ACL of each requested operation which keys of the page survive (the same `aclFiltered()` the write uses) and attaches an `abilities` object to each row. Nothing runs when the option is absent. Locks and approvals are not part of v1.

**Tech Stack:** PHP 8.5, Laravel 13, Pest. Module: `Core`.

**Spec:** `docs/superpowers/specs/2026-12-14-row-abilities-in-lists-design.md`.

## Global Constraints

- Every PHP file starts with `declare(strict_types=1);`; explicit types, closure parameters included; braces on every control structure; `final`, `readonly`, `#[Override]` where siblings use them; type coverage stays at 100%, never widened to `mixed`.
- Spec values: option name `abilities`, a list drawn from `update`, `delete`; at most one query per operation, on `whereKey($pageKeys)`; no query when the table permission is missing, when `RestrictsCrudWrites::deniedCrudWrites()` lists the operation, or when the operation's ACL has no row filter; a row carries keys only for the operations requested; the value answers permission and row ACL, never lock or approval.
- Per-row calls of `wouldRequireApproval()` or any per-model query are forbidden: the page costs two queries beyond the list's own whatever its size.
- Core stays generic: no module class or table name in `Modules/Core`.
- Tests first, seen red for the right reason. `php artisan test --compact <path>` from `laraplate/`, never with a cached config. Pint on explicit files.
- Commits in `Modules/Core`. Branch and pull request, never a direct commit to `master`; the maintainer merges. No `Co-Authored-By` line. Docs in `Modules/Core/docs/` and `docs/rag/`, English. Submodule pointers of the stack root are left to the maintainer.

## Review Focus

1. A row the caller may not update but may read must read `update: false`, and a row of another caller's ACL must never be served from this caller's cached list.
2. A page of one row and a page of 500 rows issue the same number of extra queries.
3. An operation the caller did not request has no key, so absence is never read as `false`.
4. A list over a model whose operation is denied by `deniedCrudWrites()` answers `false` without touching the database.
5. A change of an operation's ACL is visible in the next list, with the response cache on.

---

### Task 1: Measure the baseline

**Files:**
- Modify: this plan (record the numbers)

- [x] **Step 1: Pick an entity with a row ACL** on `update` (a seeded ACL filter on a model of Core or CMS) and run its list at page sizes 25 and 100 on SQLite and MySQL with the repository's benchmark protocol (`Modules/Core/app/Performance/BenchmarkRunner.php`, Xdebug off, three alternating runs). Record the median time and the query count here as the baseline. The implementation does not start without it.

**Baseline (2026-12-15).** Entity `core/users` through `GET /api/v1/select/core/users?limit=N`, as a non-superadmin caller holding `select`, `update` and `delete` with a row ACL (`id > threshold`) on `update` and `delete`, 130 users, 20 measured iterations after 3 warmups, three alternating rounds per size, Xdebug off, response served through the real HTTP kernel (`EndpointProfiler`). Median of the three round medians:

| Engine | limit 25 | limit 100 | Queries per request |
|---|---|---|---|
| MySQL (scratch database, dropped afterwards) | 27.56 ms | 27.61 ms | 4 |
| SQLite (scratch file) | 2.95 ms | 2.98 ms | 4 |

Same entity asked with `page=1&pagination=N` (the form a UI uses; the rows above came through `limit=N`):

| Engine | pagination 25 | pagination 100 | Queries per request |
|---|---|---|---|
| MySQL | 30.54 ms | 44.56 ms | 4 |
| SQLite | 6.71 ms | 18.93 ms | 4 |

The benchmark script lives outside the repository (scratch), one transaction rolled back at the end.

### Task 2: The option

**Files:**
- Modify: `Modules/Core/app/Http/Requests/ListRequest.php`, `Modules/Core/app/Casts/ListRequestData.php`
- Test: `Modules/Core/tests/Feature/Crud/ListAbilitiesOptionTest.php`

**Interfaces:**
- Produces: `ListRequestData::$abilities` as `public protected(set) array $abilities = []` (list of `'update'|'delete'`), empty when the option is absent.

- [x] **Step 1: Failing tests:** `it('reads the abilities option as a list of known operations')`; `it('refuses an unknown operation with a validation error')`; `it('leaves abilities empty when the option is absent')`.
- [x] **Step 2: Run and see them fail.** Expected: FAIL.
- [x] **Step 3: Validate and parse** the option the way sibling options of `ListRequest` are (`Rule::in(['update', 'delete'])` on an array), and fill the property in the `ListRequestData` constructor.
- [x] **Step 4: Run and see them pass. Commit** `feat(core): the abilities option of a list request`.

### Task 3: The evaluation

**Files:**
- Create: `Modules/Core/app/Services/Crud/RowAbilities.php`
- Test: `Modules/Core/tests/Feature/Crud/RowAbilitiesTest.php`

**Interfaces:**
- Consumes: `AuthorizationService::ensurePermission()`, `AuthorizationService::applyAclFiltersToQuery()`, `RestrictsCrudWrites::deniedCrudWrites()`.
- Produces: `final class RowAbilities` with `__construct(AuthorizationService $auth)` and `for(Model $model, Request $request, list<string> $operations, list<int|string> $pageKeys): array<int|string, array<string, bool>>`, keyed by primary key, holding only the requested operations.

- [x] **Step 1: Failing tests**, with the query log on:
  - `it('flags each row of a page by the row acl of each operation')`: mixed ACL, expected flags per key.
  - `it('runs no row query for an operation the caller has no table permission for')`: all `false`, zero queries.
  - `it('runs no row query for an operation the model denies')`: all `false`, zero queries.
  - `it('runs no row query when the operation has no row filter')`: all `true`, zero queries.
  - `it('costs the same number of queries for one row and for a full page')`.
  - `it('returns keys only for the requested operations')`.
- [x] **Step 2: Run and see them fail.** Expected: FAIL, class not found.
- [x] **Step 3: Implement `for()`:** per operation resolve the permission name with `ensurePermission()` for `update` or `delete` (a missing permission means all `false`), skip when denied by the model, build `$model->newQuery()->whereKey($pageKeys)`, apply `applyAclFiltersToQuery()`, read the surviving keys with `pluck`. Skip the query when the ACL has no row filter (read `checkedAclFilters()` through the service's public surface; add a public method `hasRowAclFilters(Model $model, string $permission): bool` on `AuthorizationService` if none exists).
- [x] **Step 4: Run and see them pass. Commit** `feat(core): evaluate the update and delete abilities of the rows of a page`.

### Task 4: Wire it into the list

**Files:**
- Modify: `Modules/Core/app/Services/Crud/CrudService.php` (`list()`, `buildSearchMeta()` or the list's meta builder), `Modules/Core/app/Services/Crud/DTOs/CrudMeta.php`
- Test: `Modules/Core/tests/Feature/Crud/ListAbilitiesTest.php`

**Interfaces:**
- Consumes: `RowAbilities::for()`, `ListRequestData::$abilities`.
- Produces: each row of a list answer carries `_abilities: {update?: bool, delete?: bool}` when the option is on (renamed from `abilities` on 2026-12-16, see Follow-up); the meta names the operations evaluated (`abilities` key).

- [x] **Step 1: Failing tests:** `it('adds abilities to each row only when asked')`; `it('adds no query without the option')` (query count equal to the same list without it, asserted on the log); `it('names the evaluated operations in the meta')`; `it('does not share a cached list between callers with different ACL')` with the response cache on; `it('shows a changed acl in the next list')` (Review Focus 5).
- [x] **Step 2: Run and see them fail.** Expected: FAIL.
- [x] **Step 3: Implement** the call after the page is materialized and before the response is built, mapping the keys to rows by the primary key. Facets and aggregates ignore the option.
- [x] **Step 4: Settle the open point of the spec:** if the last test fails because a change of the ACL does not invalidate a cached list, add the operation's ACL to the dependency set a list resolves in `CrudResponseCache` for requests that ask for abilities, and record the finding here.
  - **Finding (2026-12-15):** no change needed. With the response cache on, an identical second request is served with zero queries on the table, and a change of the operation's ACL shows in the next list (`ListAbilitiesTest`: `it('shows a changed acl in the next list')`, asserted after proving the repeat was a cache hit). The permission's ACL is already part of the dependencies a list resolves.
- [x] **Step 5: Run the Crud, Controllers and Cache suites and `composer test:type-coverage`.** Expected: PASS, 100%. Pint on the touched files. **Commit** `feat(core): a list can say which of its rows the caller may update or delete`.

### Task 5: Measure and close

**Files:**
- Modify: `Modules/Core/docs/CRUD_SYSTEM.md`, `Modules/Core/docs/rag/MODULE.md`, this plan

- [x] **Step 1: Re-run the benchmark of Task 1** with the option on and off, same entity, same sizes. Record both medians and the query counts here. If the option adds more than two queries or the median grows by more than a few percent with it off, stop and fix before closing.
- [x] **Step 2: Document** the option, the shape, the meta key and the "indicative, not a promise" rule in `CRUD_SYSTEM.md`, and the behaviour in `docs/rag/MODULE.md`.
- [x] **Step 3: Close the plan:** delivery status with the divergences and the measured costs, the `**Documented in:**` line, `status: completed`, every box resolved.
- [-] **Step 4: Ask the maintainer about a release** after the merge (last tag and `scripts/version.sh core --dry-run` first). Never release without a go-ahead. Not done here: the question belongs after the merge, and the maintainer decided to cut one minor at the end of the day for the work merged so far.

## Delivery status (2026-12-15): delivered

All five tasks are done; Task 5 Step 4 is `- [-]`: the release question belongs after the merge. The code is in `laracore` (branch `feat/row-abilities`, commits `feat(core): the abilities option of a list request`, `feat(core): evaluate the update and delete abilities of the rows of a page`, `feat(core): a list can say which of its rows the caller may update or delete`, `docs(core): document the abilities option of a list`).

**Documented in:** `Modules/Core/docs/CRUD_SYSTEM.md` (section Row abilities: `abilities`), `Modules/Core/docs/rag/MODULE.md` (paragraph Row abilities).

**Measured cost** (same script, entity `core/users`, 130 users, caller with a row ACL on `update` and `delete`, `page=1&pagination=N`, 20 iterations after 3 warmups, three alternating rounds, Xdebug off; median of the round medians).

| Engine | Option | 25 rows | 100 rows | Queries |
|---|---|---|---|---|
| MySQL, steady state (ACL cached) | off | 25.20 ms | 37.29 ms | 3 |
| MySQL, steady state | `update` + `delete` | 36.83 ms | 51.81 ms | 5 |
| SQLite, steady state | off | 6.63 ms | 19.38 ms | 3 |
| SQLite, steady state | `update` + `delete` | 7.45 ms | 19.88 ms | 5 |

The option adds exactly two queries (one by key per operation), the same for 25 and 100 rows. On MySQL they cost about 11 to 14 ms because the server is remote; on SQLite under 1 ms. With the option off the list is unchanged: inside a rolled-back transaction (the mode of the Task 1 baseline, where the ACL resolutions are not cached) it reads 28.36 and 40.76 ms on MySQL and 6.99 and 19.02 ms on SQLite, with 4 queries, against the baseline 30.54, 44.56, 6.71 and 18.93 ms: noise, no change. In that transaction mode the option adds 14 queries (18 in all), which are the uncached resolutions of the `update` and `delete` permissions and their ACL, not per-row work; outside a transaction they come from the cache.

**Divergences from the plan.**
- The table permission and the model's refusal are read with `AuthorizationService::resolveUser()` and `userHolds()` plus `PermissionName::forModel()`, not `ensurePermission()`, which throws and wants an entity and connection pair. `userHolds()` is the check the write gate ends in.
- `delete` answers the `delete` permission, as the spec says (the soft delete of `inactivate`). The hard delete route checks `forceDelete`: a client that wires its delete button to the hard delete would see a different permission. One line in `RowAbilities::allowedKeys()` changes it.
- An ACL whose scope node no longer applies reads as `false` for that operation (fail closed), as the write refuses it.
- `AuthorizationService::hasRowAclFilters()` was added, as the plan allowed.
- `CrudService` builds `RowAbilities` where it uses it instead of taking a new constructor dependency: many tests build the service by hand with two arguments.
- Step 4 of Task 4 needed no change: a change of the operation's ACL already shows in the next list and a repeated list is served by the cache (both asserted).
- The request validates `abilities` with `sometimes|array` and `Rule::in(['update', 'delete'])` on each element; a repeated operation is read once.

**Final review.** A fresh reviewer found two Important points. (1) A host list with `with_extended` evaluated the abilities of the extended rows against the host: the rows are upcast to their extenders, so the key belongs to another table. Fixed: the option is ignored there, as in a grouped list, with no `meta.abilities` (`MixedHostAbilitiesTest`, red then green). (2) The `delete` flag follows the `delete` permission, which only the `/app` `inactivate` route checks; the `/delete` route of `/app` and `/api/v1` checks `forceDelete`. The ruling stands (spec wording), and the documentation example moved to `/app` and states which route the flag describes.

**Deferred at review (see the Follow-up below for what was done).** A model with a real `abilities` column, a preset dynamic field of that name or a fixed projection (`Media` for API callers) loses or overwrites the key on its rows. A model with a composite or missing primary key (a `DynamicEntity` over such a table) fails with a type error when the option is asked. `/search`, facets and aggregate accept the option and ignore it. A cached list can keep a stale flag when the ACL of the operation reads related data or a time placeholder (documented). The two-caller cache test shows the callers' answers differ, not the cache key's composition. No lock or approval state in v1, as the spec says.

**Follow-up (2026-12-16), before the first merge.** The deferred points were taken up with the user, one by one:
- The row attribute is `_abilities`, not `abilities` (a model with a real `abilities` column or a projected field keeps its own value; the user chose the name, the UI is not written yet). The option and `meta.abilities` keep their names. This diverges from the spec's row shape `abilities: {...}`; the spec stays a record of the day it was written.
- `/search`, `/facets`, `/aggregate` and `/freshness` refuse the option with a validation error instead of ignoring it (`ListRequest::acceptsAbilities()`; `ListAbilitiesOptionTest`). Facets, aggregate and freshness were red first; search is checked through a probe route, because the search route answers 400 without a configured engine whatever the option.
- A composite or missing primary key was not fixed because it does not arise: a list on such a model fails earlier, on the tie-break `order by` on the key that `QueryBuilder` always adds, with or without the option. The stubs written to prove it were dropped.
- Test gaps closed: string keys (`RowAbilitiesTest`), 3 against 40 rows with the same two key queries, the cached list per set of requested operations, a grouped list that has rows (`ListAbilitiesTest`). They passed on first run: they pin behaviour that already held.
- Left as is, on the user's ruling: a cached flag can be stale when the operation ACL reads related data or `@now`. A change of the ACL already refreshes the cached list (asserted), and the cache key holds the user, roles and token; whether a change of permissions or a logout purges the keys of the user is a separate question, not checked here and not part of this plan.
