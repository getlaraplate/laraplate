---
status: completed
module: core
created_on: 2026-12-17
---
# CRUD Write Routes Take Many Records Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The existing CRUD write routes accept an array of records or one patch on a list of keys and answer one outcome per record, and the `POST /crud/bulk` route and everything that served only it are removed.

**Architecture:** `ModifyRequest` recognises a many-records body before validation and validates only its envelope; a new `ManyRecordsData` turns it into one single-record request per record (what `BulkRequestData::forRecord()` does today). `CrudService::many()` runs each through the existing single write in its own transaction and collects `BulkOutcome`s. The controller's write actions branch on `isMany()`; a single request takes the path it takes today.

**Tech Stack:** PHP 8.5, Laravel 13, Pest. Module: `Core`.

**Spec:** `docs/superpowers/specs/2026-12-17-crud-write-routes-take-many-records-design.md`. It replaces phase 2 of `2026-12-14-bulk-operations-with-per-record-outcome-design.md`; the work already on this branch (outcome object, `BulkRefusal`, Filament actions, the per-record loop) is the starting point.

## Global Constraints

- Every PHP file starts with `declare(strict_types=1);`; explicit types, closure parameters included; braces on every control structure; `final`, `readonly`, `#[Override]` where siblings use them. `composer test:type-coverage` stays at 100% and no `@phpstan-ignore` is added.
- Spec values: statuses `applied | captured | refused | not_found`; answer `[{index, id, status, error?}]` in request order, `200`; cap `core.crud.bulk_max_ids` (default `200`), `422` beyond it; a single request answers byte for byte as today; no all-or-nothing mode.
- Each record has its own transaction, permission check, row ACL and approval capture; the table permission and `RestrictsCrudWrites` are checked once for the whole request.
- Core stays generic: no `Modules\CMS` class or table name in `Modules/Core`.
- Tests first, seen red for the right reason. `vendor/bin/pest <files>` from the worktree root, never with a cached config. Pint on explicit files, never `--dirty`.
- Commits in `Modules/Core` on `feat/bulk-operations`. No `Co-Authored-By` line. Docs in `Modules/Core/docs/` and `docs/rag/`, English.

## Review Focus

1. A single request (scalar key, object body) answers exactly as before on every write route: status code and body.
2. The same key twice, in either form, is a `422` that writes nothing, and `5` and `"5"` are one key.
3. A `unique` rule over a patch on several keys refuses the keys it collides on, each with its reason, and never aborts the rest.
4. A list on a route that nobody may write is one `403` for the whole request, not N refusals.
5. An `insert` list whose element is refused or captured reports an `index` with `id: null`, so the client can map it.

---

### Task 1: The outcome carries its position, and an insert may have no key yet

**Files:**
- Modify: `Modules/Core/app/Services/Crud/DTOs/BulkOutcome.php`, `Modules/Core/app/Services/Crud/BulkRefusal.php`
- Test: `Modules/Core/tests/Unit/Services/Crud/BulkOutcomeTest.php`

**Interfaces:**
- Produces: `BulkOutcome::__construct(int|string|null $id, BulkOutcomeStatus $status, ?string $error = null, ?int $index = null)`; `toArray(): array{index?: int, id: int|string|null, status: string, error?: string}` (`index` present only when set, so the Filament use is unchanged); `BulkRefusal::outcomeFor(int|string|null $id, Throwable $exception, ?int $index = null): ?BulkOutcome`.

- [x] **Step 1: Write the failing tests** in `BulkOutcomeTest.php`: an outcome with `index: 2` and `id: null` serialises to `['index' => 2, 'id' => null, 'status' => 'refused', 'error' => 'x']`; one without an index serialises as before; `BulkRefusal::outcomeFor(null, $exception, 1)` keeps the index on a mapped refusal.
- [x] **Step 2: Run them.** Expected: FAIL (constructor has no `index`).
- [x] **Step 3: Implement** the signatures above.
- [x] **Step 4: Run `BulkOutcomeTest` and the Filament bulk tests.** Expected: PASS. **Commit** `feat(core): a bulk outcome carries its position`.

### Task 2: A many-records body, recognised and split

**Files:**
- Create: `Modules/Core/app/Casts/ManyRecordsData.php`
- Modify: `Modules/Core/app/Http/Requests/ModifyRequest.php`
- Test: `Modules/Core/tests/Feature/Crud/ManyRecordsRequestTest.php`

**Interfaces:**
- Consumes: `CrudReadCaps::bulkIds(): int`; `CrudRequestData::__construct(...)` as `BulkRequestData` uses it.
- Produces: `ModifyRequest::isMany(): bool` (true for a JSON array body, or for an object whose primary-key field holds a list); `ModifyRequest::parsedMany(): ManyRecordsData`; `ManyRecordsData` (final, extends `CrudRequestData`) with `string $verb` (`insert|update|delete|activate|inactivate|lock|unlock`, read from the route url) and `list<array<string, mixed>> $records` (one full single-record body each, the object form expanded to its keys; a key repeated is dropped, `5` and `"5"` read as the model keys by); `forRecord(int $index): ModifyRequestData`, the single-record request validated by the rules of the single route. Update and insert validate the record's fields; every other verb validates as a delete does, by the key only.

- [x] **Step 1: Write the failing tests**: both forms produce `isMany()` and the expected records; an object with a scalar key is not many; `forRecord()` on an update refuses a record the model's rules refuse, and on activate validates the key only; `422` for an empty array, an array of scalars, an element that is not an object, the same key twice, more than `bulkIds()` records, the object form on `insert`, and the object form on a composite-key entity (composite keys take the array form only: a record names each key column).
- [x] **Step 2: Run them.** Expected: FAIL.
- [x] **Step 3: Implement.** In `ModifyRequest::prepareForValidation()` detect the many form from the raw JSON body (`json()->all()`), not from the merged input, and return before the per-record rules, with `rules()` returning the envelope rules only; `ManyRecordsData` takes over the body of `BulkRequestData::forRecord()` (headers minus `Content-Type` and `Content-Length`, user and route resolvers, session, `validateResolved()`).
- [x] **Step 4: Run the new test and `tests/Feature/Crud`.** Expected: PASS. **Commit** `feat(core): a modify request can name many records`.

### Task 3: `CrudService::many()`

**Files:**
- Modify: `Modules/Core/app/Services/Crud/CrudService.php`
- Test: `Modules/Core/tests/Feature/Crud/CrudServiceManyTest.php`

**Interfaces:**
- Consumes: `ManyRecordsData::forRecord(int $index): ModifyRequestData`; the single `insert`, `update`, `delete`, `activate`, `inactivate`, `lock`, `unlock`.
- Produces: `CrudService::many(ManyRecordsData $requestData): CrudResult`, `statusCode` `200`, `data` the list of `BulkOutcome::toArray()` in request order. It replaces `bulk()` and `bulkOutcomeOf()`.

- [x] **Step 1: Write the failing tests** by porting `CrudServiceBulkTest` to `many()`, adding: `insert` reports `applied` with the created key and `captured` with `id: null`; `lock`/`unlock` per record; a mixed batch (allowed, captured, forbidden, locked, missing key); a fault on one record is reported and the others run; the whole-request `403` when the table permission is missing.
- [x] **Step 2: Run them.** Expected: FAIL.
- [x] **Step 3: Implement** `many()` from the body of `bulk()`: the permission and `assertCrudWriteAllowed()` checks per verb once (insert: `insert`; update: `update`; activate: `restore`; inactivate: `delete`; delete: `forceDelete` with the `delete` guard; lock and unlock: the permission their single write asks), then one transaction per record on `$model->getConnection()` and the classification `bulkOutcomeOf()` has today (captured on `202`, not found on an update that returns no record or a delete that deleted none, `BulkRefusal` for the rest, an unmapped fault reported and refused).
- [x] **Step 4: Run the new test and the Crud suite.** Expected: PASS. **Commit** `feat(core): CrudService::many runs each record as its own write`.

### Task 4: The write routes take both forms

**Files:**
- Modify: `Modules/Core/app/Http/Controllers/CrudController.php`
- Test: `Modules/Core/tests/Feature/Controllers/CrudManyRecordsTest.php`

**Interfaces:**
- Consumes: `ModifyRequest::isMany()`, `parsedMany()`, `CrudService::many()`.
- Produces: `insert`, `update`, `delete`, `doActivateOperation` (activate, inactivate), `lock`, `unlock` answer `many()`'s result when `isMany()`, and take their current path otherwise.

- [x] **Step 1: Write the failing tests** through the routes: both forms on `core.crud.replace`, `core.crud.delete` (also by `POST`), `core.crud.insert`, activate, inactivate, lock, unlock; one outcome per record in order; a single request unchanged (status and body asserted against the pre-change answer); the object form with an invalid patch is one `422` with nothing written; a `unique` field patched on three keys refuses the colliding ones with a reason; the cap; `403` for all; `insert`, `update` and `delete` on `/api/v1` and the `expose_api` switch.
- [x] **Step 2: Run them.** Expected: FAIL.
- [x] **Step 3: Implement** the branch in each action, one shared private helper so the seven actions do not repeat the try/catch. The object form validates its patch once, before any write, against the rules that do not depend on the record; the rules that do (`unique` excluding the record) are evaluated per key by `forRecord()`.
- [x] **Step 4: Run the new test and `tests/Feature/Controllers`.** Expected: PASS. **Commit** `feat(core): the CRUD write routes take many records`.

### Task 5: Remove the bulk route and what only it used

**Files:**
- Delete: `Modules/Core/app/Http/Requests/BulkRequest.php`, `Modules/Core/app/Casts/BulkRequestData.php`, `Modules/Core/tests/Feature/Crud/BulkRequestTest.php`, `Modules/Core/tests/Feature/Crud/CrudServiceBulkTest.php`, `Modules/Core/tests/Feature/Controllers/CrudBulkTest.php`
- Modify: `Modules/Core/routes/crud.php`, `Modules/Core/app/Http/Controllers/CrudController.php`, `Modules/Core/app/Services/Crud/CrudService.php`, `Modules/Core/tests/Feature/Controllers/CrudBulkModifyPagingTest.php`

- [x] **Step 1: Rewrite `CrudBulkModifyPagingTest`** to "accepts a list of keys and writes each by its own single write": a list on `delete`, `update` and `lock` writes every record, and a spy on the single write sees one whole key per call.
- [x] **Step 2: Delete** the route (`core.crud.bulk`, `core.api.bulk`), `CrudController::bulk()`, `CrudService::bulk()`, `BulkRequest`, `BulkRequestData`, their tests, and any import left over. Search the module for the names to be sure nothing refers to them.
- [x] **Step 3: Run `tests/Feature/Crud`, `tests/Feature/Controllers`, `tests/Feature/Filament`, `composer test:type-coverage`, PHPStan on the touched files.** Expected: PASS, 100%, no new findings. **Commit** `refactor(core): remove the bulk route`.

### Task 6: Documentation and closing

**Files:**
- Modify: `Modules/Core/docs/CRUD_SYSTEM.md`, `Modules/Core/docs/rag/MODULE.md`, `Modules/Core/README.md` (the `core.crud.bulk_max_ids` row now says the cap of many records), this plan, `docs/superpowers/plans/2026-12-14-bulk-operations-with-per-record-outcome.md`

- [x] **Step 1: Rewrite** the "Bulk writes" section of `CRUD_SYSTEM.md` and the `MODULE.md` paragraph for the two forms, the rules, the answer and the surfaces; drop the endpoint-table row and file-structure rows of the bulk route.
- [x] **Step 2: Close this plan**: `status: completed`, a `## Delivery status (date): ...` section with `**Documented in:**` and any divergence. In the 2026-12-14 plan, add to its delivery status that Task 5 (the route) was replaced by this plan.
- [x] **Step 3: Run `ClosedPlansPointToDocumentationTest`, Pint on the touched PHP files.** Expected: this plan passes (the failure for `2026-12-14-crud-write-path-integrity.md` is not ours).
- [-] **Step 4: Ask whether to cut a Core release**, reading the last tag, the pending commits and `scripts/version.sh core --dry-run` first; never release without a go-ahead. Not done here: the question belongs after the merge.

## Delivery status (2026-12-17): delivered

All six tasks are done; Task 6 Step 4 is `- [-]`: the release question belongs after the merge. The code is in `laracore` (branch `feat/bulk-operations`): `ModifyRequest::isMany()` / `parsedMany()` recognise the two body forms, `ManyRecordsData` builds the single-record request of each record, `CrudService::many()` runs each in its own transaction and `CrudController::writeOrMany()` serves `insert`, `update`, `delete`, `activate`, `inactivate`, `lock` and `unlock`. `POST /crud/bulk`, `BulkRequest`, `BulkRequestData`, `CrudController::bulk()` and `CrudService::bulk()` are gone; `BulkOutcome`, `BulkRefusal` and the Filament bulk actions stay.

**Documented in:** `Modules/Core/docs/CRUD_SYSTEM.md` (section Writing many records), `Modules/Core/docs/rag/MODULE.md` (paragraph Writing many records), `Modules/Core/README.md` (`core.crud.bulk_max_ids`).

**Divergences from the plan and the spec:**

- An entity with a composite key takes the array form only: the object form (a list in the key field) cannot be told from a single request when the key is several columns. The spec text was amended; no composite-key model exists in the tests, so this is not exercised.
- A repeated key is a `422` (the removed bulk route de-duplicated silently); `5`, `"5"`, `" 5"` and `"05"` are one key.
- `lock` and `unlock` check only the model's write guard once: their permission depends on the shape of the lock (freeze or lease), so it is asked of each record and a refusal is that record's. The spec line "403 for all" does not hold for them.
- The shared patch is refused as a whole only when no key accepts it (the final review showed that judging by the first record alone made the answer depend on the order of the keys and wrongly failed rules that read the record, such as `SettingValue`).
- The rewrite of `CrudBulkModifyPagingTest` was done in Task 4, not Task 5, because a list stopped being refused at the request layer in Task 2.
- The id of a record with a composite key is its key columns joined by a comma.

**Deferred minors from the final review:** a float spelling of a key (`5.0`), and any spelling of a composite key in the array form, slips past the duplicate check, so the record can be written twice; an insert that is refused or captured reports the `id` its body carried (ignored by the write on an incrementing model) instead of `null`, and two insert bodies carrying the same ignored `id` are a duplicate `422`; a per-record `connection` in the array form leaves the up-front permission check and the transaction on the default connection (each single write re-checks its own permission).

**Settled after the merge (2026-12-17, branch `fix/many-records-minors`):** an insert on an incrementing model reports `null` unless it is applied (and then the created key), and its body's `id` is no longer a duplicate; a record naming its own `connection` is a `422`; the Filament notification puts each line on its own row. A float spelling (`5.0`) of a single key is already caught by the duplicate check (pinned by a test). Still open: a composite key spelled differently in the array form, which has no stub model to test against.
