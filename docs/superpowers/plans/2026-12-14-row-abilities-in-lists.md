---
status: open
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

- [ ] **Step 1: Pick an entity with a row ACL** on `update` (a seeded ACL filter on a model of Core or CMS) and run its list at page sizes 25 and 100 on SQLite and MySQL with the repository's benchmark protocol (`Modules/Core/app/Performance/BenchmarkRunner.php`, Xdebug off, three alternating runs). Record the median time and the query count here as the baseline. The implementation does not start without it.

### Task 2: The option

**Files:**
- Modify: `Modules/Core/app/Http/Requests/ListRequest.php`, `Modules/Core/app/Casts/ListRequestData.php`
- Test: `Modules/Core/tests/Feature/Crud/ListAbilitiesOptionTest.php`

**Interfaces:**
- Produces: `ListRequestData::$abilities` as `public protected(set) array $abilities = []` (list of `'update'|'delete'`), empty when the option is absent.

- [ ] **Step 1: Failing tests:** `it('reads the abilities option as a list of known operations')`; `it('refuses an unknown operation with a validation error')`; `it('leaves abilities empty when the option is absent')`.
- [ ] **Step 2: Run and see them fail.** Expected: FAIL.
- [ ] **Step 3: Validate and parse** the option the way sibling options of `ListRequest` are (`Rule::in(['update', 'delete'])` on an array), and fill the property in the `ListRequestData` constructor.
- [ ] **Step 4: Run and see them pass. Commit** `feat(core): the abilities option of a list request`.

### Task 3: The evaluation

**Files:**
- Create: `Modules/Core/app/Services/Crud/RowAbilities.php`
- Test: `Modules/Core/tests/Feature/Crud/RowAbilitiesTest.php`

**Interfaces:**
- Consumes: `AuthorizationService::ensurePermission()`, `AuthorizationService::applyAclFiltersToQuery()`, `RestrictsCrudWrites::deniedCrudWrites()`.
- Produces: `final class RowAbilities` with `__construct(AuthorizationService $auth)` and `for(Model $model, Request $request, list<string> $operations, list<int|string> $pageKeys): array<int|string, array<string, bool>>`, keyed by primary key, holding only the requested operations.

- [ ] **Step 1: Failing tests**, with the query log on:
  - `it('flags each row of a page by the row acl of each operation')`: mixed ACL, expected flags per key.
  - `it('runs no row query for an operation the caller has no table permission for')`: all `false`, zero queries.
  - `it('runs no row query for an operation the model denies')`: all `false`, zero queries.
  - `it('runs no row query when the operation has no row filter')`: all `true`, zero queries.
  - `it('costs the same number of queries for one row and for a full page')`.
  - `it('returns keys only for the requested operations')`.
- [ ] **Step 2: Run and see them fail.** Expected: FAIL, class not found.
- [ ] **Step 3: Implement `for()`:** per operation resolve the permission name with `ensurePermission()` for `update` or `delete` (a missing permission means all `false`), skip when denied by the model, build `$model->newQuery()->whereKey($pageKeys)`, apply `applyAclFiltersToQuery()`, read the surviving keys with `pluck`. Skip the query when the ACL has no row filter (read `checkedAclFilters()` through the service's public surface; add a public method `hasRowAclFilters(Model $model, string $permission): bool` on `AuthorizationService` if none exists).
- [ ] **Step 4: Run and see them pass. Commit** `feat(core): evaluate the update and delete abilities of the rows of a page`.

### Task 4: Wire it into the list

**Files:**
- Modify: `Modules/Core/app/Services/Crud/CrudService.php` (`list()`, `buildSearchMeta()` or the list's meta builder), `Modules/Core/app/Services/Crud/DTOs/CrudMeta.php`
- Test: `Modules/Core/tests/Feature/Crud/ListAbilitiesTest.php`

**Interfaces:**
- Consumes: `RowAbilities::for()`, `ListRequestData::$abilities`.
- Produces: each row of a list answer carries `abilities: {update?: bool, delete?: bool}` when the option is on; the meta names the operations evaluated (`abilities` key).

- [ ] **Step 1: Failing tests:** `it('adds abilities to each row only when asked')`; `it('adds no query without the option')` (query count equal to the same list without it, asserted on the log); `it('names the evaluated operations in the meta')`; `it('does not share a cached list between callers with different ACL')` with the response cache on; `it('shows a changed acl in the next list')` (Review Focus 5).
- [ ] **Step 2: Run and see them fail.** Expected: FAIL.
- [ ] **Step 3: Implement** the call after the page is materialized and before the response is built, mapping the keys to rows by the primary key. Facets and aggregates ignore the option.
- [ ] **Step 4: Settle the open point of the spec:** if the last test fails because a change of the ACL does not invalidate a cached list, add the operation's ACL to the dependency set a list resolves in `CrudResponseCache` for requests that ask for abilities, and record the finding here.
- [ ] **Step 5: Run the Crud, Controllers and Cache suites and `composer test:type-coverage`.** Expected: PASS, 100%. Pint on the touched files. **Commit** `feat(core): a list can say which of its rows the caller may update or delete`.

### Task 5: Measure and close

**Files:**
- Modify: `Modules/Core/docs/CRUD_SYSTEM.md`, `Modules/Core/docs/rag/MODULE.md`, this plan

- [ ] **Step 1: Re-run the benchmark of Task 1** with the option on and off, same entity, same sizes. Record both medians and the query counts here. If the option adds more than two queries or the median grows by more than a few percent with it off, stop and fix before closing.
- [ ] **Step 2: Document** the option, the shape, the meta key and the "indicative, not a promise" rule in `CRUD_SYSTEM.md`, and the behaviour in `docs/rag/MODULE.md`.
- [ ] **Step 3: Close the plan:** delivery status with the divergences and the measured costs, the `**Documented in:**` line, `status: completed`, every box resolved.
- [ ] **Step 4: Ask the maintainer about a release** after the merge (last tag and `scripts/version.sh core --dry-run` first). Never release without a go-ahead.
