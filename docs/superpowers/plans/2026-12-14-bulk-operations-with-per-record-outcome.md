---
status: completed
module: core
created_on: 2026-12-14
---
# Bulk Operations With the Outcome of Each Record Implementation Plan

> **For agentic workers:** execute task by task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Goal:** Acting on many rows at once reports, for each row, whether it was applied, captured for approval, refused with a reason, or not found, in the Filament tables first and then through one API route.

**Architecture:** One outcome value object (`BulkOutcome`) is shared by both phases. Filament bulk actions loop over the selected records through the same single-record path as the row action and end with one notification. The API route runs each id as its own unit through the existing `CrudService` write methods, so permission, row ACL, lock and approval capture are the single-record ones. A refusal or a failure of one id never aborts the others; there is no all-or-nothing mode.

**Tech Stack:** PHP 8.5, Laravel 13, Filament 5, Pest. Module: `Core`.

**Spec:** `docs/superpowers/specs/2026-12-14-bulk-operations-with-per-record-outcome-design.md`.

## Global Constraints

- Every PHP file starts with `declare(strict_types=1);`; explicit types, closure parameters included; braces on every control structure; `final`, `readonly`, `#[Override]` where siblings use them; type coverage stays at 100%, never widened to `mixed`.
- Spec values: statuses `applied | captured | refused | not_found`; answer shape `[{id, status, error?}]`; cap `core.crud.bulk_max_ids` default `200`, `422` beyond it; operations `update` (needs `changes`), `activate`, `inactivate`, `delete`; route `POST /crud/bulk/{module}/{entity}` in `Modules/Core/routes/crud.php`; no all-or-nothing mode.
- Each id has its own transaction, permission check and approval capture; the capture result reuses `CrudService::capturedResult()`.
- Core stays generic: no `Modules\CMS` class or table name in `Modules/Core`.
- Tests first, seen red for the right reason. `php artisan test --compact <path>` from `laraplate/`, never with a cached config. Pint on explicit files.
- Commits in `Modules/Core`. Branch and pull request, never a direct commit to `master`; the maintainer merges. No `Co-Authored-By` line. Docs in `Modules/Core/docs/` and `docs/rag/`, English; the config key is documented in the Core README. Submodule pointers of the stack root are left to the maintainer.

## Review Focus

1. A mixed batch (allowed, captured, forbidden, locked, missing id) writes only the allowed ids and reports every id exactly once.
2. A duplicated id in `ids` is processed once and reported once.
3. An id the caller may not read must answer `not_found`, not `refused`, so the answer does not reveal that it exists.
4. A record locked or frozen by someone else is a refusal with a reason, not a `500`.
5. A bulk edit of live content is captured per record, exactly as the single edit is.

---

### Task 1: The outcome value object

**Files:**
- Create: `Modules/Core/app/Services/Crud/DTOs/BulkOutcome.php`, `Modules/Core/app/Services/Crud/DTOs/BulkOutcomeStatus.php`
- Test: `Modules/Core/tests/Unit/Crud/BulkOutcomeTest.php`

**Interfaces:**
- Produces: `enum BulkOutcomeStatus: string { Applied = 'applied'; Captured = 'captured'; Refused = 'refused'; NotFound = 'not_found'; }`; `final readonly class BulkOutcome` with `__construct(public int|string $id, public BulkOutcomeStatus $status, public ?string $error = null)`, `toArray(): array{id: int|string, status: string, error?: string}` (no `error` key when null).

- [x] **Step 1: Failing tests** `it('serializes an outcome without an error key when there is none')` and `it('refuses an error on an applied outcome')`.
- [x] **Step 2: Run and see them fail.** Expected: FAIL, class not found.
- [x] **Step 3: Implement** the enum and the value object.
- [x] **Step 4: Run and see them pass. Commit** `feat(core): the outcome of one record in a bulk operation`.

### Task 2: Filament bulk actions report each record

**Files:**
- Create: `Modules/Core/app/Filament/Utils/ReportsBulkOutcome.php` (trait with `static function bulkOutcomeNotification(list<BulkOutcome> $outcomes): Notification`)
- Modify: `Modules/Core/app/Filament/Utils/HasTable.php` (the bulk actions `freeze`, `unfreeze`, `reindex`, `DeleteBulkAction`, `RestoreBulkAction`, `ForceDeleteBulkAction`), `Modules/Core/app/Filament/Utils/ReportsApprovalOutcome.php` (expose how it decides a captured record)
- Test: `Modules/Core/tests/Feature/Filament/BulkActionsOutcomeTest.php`

**Interfaces:**
- Consumes: `BulkOutcome`, `BulkOutcomeStatus`.
- Produces: `ReportsBulkOutcome::runPerRecord(Collection $records, Operation $operation, Closure $apply): list<BulkOutcome>`, which isolates each record so one refusal does not stop the loop.

- [x] **Step 1: Read** `ReportsApprovalOutcome::reportingApprovalOutcome()` and the lock and approval exceptions the single row actions already turn into notifications. List here the exceptions mapped to `Refused`; any other exception aborts the loop as today.
- [x] **Step 2: Failing tests**, driving each bulk action through Filament's table test helpers on a model with approvals and locking: `it('lists applied, captured and refused records in one notification')`; `it('keeps applying after a record is refused')`; `it('reports a frozen record as refused with the reason, not as applied')` (today `freeze` and `unfreeze` skip silently); `it('applies a delete only to the records the caller may delete')`.
- [x] **Step 3: Run and see them fail.** Expected: FAIL.
- [x] **Step 4: Implement** `runPerRecord()` and `bulkOutcomeNotification()`, and route the six bulk actions through them. The notification lists the three kinds with counts and the reason per refused record, capped at the first 10 reasons with a "and N more" line.
- [x] **Step 5: Run the Filament and Approvals suites** of Core. Expected: PASS. Pint on the touched files, **commit** `feat(core): bulk table actions report the outcome of each record`.

### Task 3: The request and the cap

**Files:**
- Create: `Modules/Core/app/Http/Requests/BulkRequest.php`, `Modules/Core/app/Casts/BulkRequestData.php`
- Modify: `Modules/Core/config/config.php` (`crud.bulk_max_ids`)
- Test: `Modules/Core/tests/Feature/Crud/BulkRequestTest.php`

**Interfaces:**
- Produces: `BulkRequestData` with `operation: string`, `ids: list<int|string>` (de-duplicated, order kept), `changes: array<string, mixed>`, `forRecord(int|string $id): ModifyRequestData` built the way `ModifyRequest::parsed()` builds one.

- [x] **Step 1: Failing tests:** `it('refuses an unknown operation')`; `it('refuses update without changes')`; `it('answers 422 above the configured cap')`; `it('de-duplicates ids and keeps their order')`.
- [x] **Step 2: Run and see them fail.** Expected: FAIL.
- [x] **Step 3: Implement** the request and the data class; `crud.bulk_max_ids` defaults to `200` with a PHPDoc line like its siblings.
- [x] **Step 4: Run and see them pass. Commit** `feat(core): the request of a bulk operation`.

### Task 4: `CrudService::bulk()`

**Files:**
- Modify: `Modules/Core/app/Services/Crud/CrudService.php`
- Test: `Modules/Core/tests/Feature/Crud/CrudServiceBulkTest.php`

**Interfaces:**
- Consumes: `BulkRequestData::forRecord()`, `BulkOutcome`.
- Produces: `CrudService::bulk(BulkRequestData $requestData): CrudResult` whose `data` is `list<array{id, status, error?}>`, in the order of `ids`.

- [x] **Step 1: Failing tests** with the batch of Review Focus 1: allowed, captured (a model with approvals), forbidden by row ACL, locked by another user, missing id. Assert one outcome per id in order, only the allowed id written, the captured one stored as a pending `Modification`, the ACL-hidden id answering `not_found`.
- [x] **Step 2: Run and see them fail.** Expected: FAIL.
- [x] **Step 3: Implement `bulk()`:** for each id call the existing `update`, `activate`/`inactivate` (through `doActivateOperation`) or `delete` with `forRecord($id)`; classify the result (`capturedResult()` shape means `Captured`; zero rows found means `NotFound`; the write exceptions the controller maps through `handleServiceCall` mean `Refused` with their message). Any other exception for one id is `Refused` with a generic message and is reported through `report()`; it never aborts the loop.
- [x] **Step 4: Run Task 4 tests and the Crud, Approvals and Locking suites.** Expected: PASS. **Commit** `feat(core): run a write over many records, one outcome each`.

### Task 5: The route

**Files:**
- Modify: `Modules/Core/routes/crud.php`, `Modules/Core/app/Http/Controllers/CrudController.php`
- Test: `Modules/Core/tests/Feature/Controllers/CrudBulkControllerTest.php`

**Interfaces:**
- Produces: `CrudController::bulk(BulkRequest $request): Response`, route name `crud.bulk`, `POST /crud/bulk/{module}/{entity}`, registered before the domain-action catch-all (`crud.php` is required first in `web.php`).

- [x] **Step 1: Failing tests:** `it('answers one outcome per id')`; `it('answers 422 beyond the cap')`; `it('is refused to a caller without the permission of the operation')` (the table-level permission is checked once, before any id); `it('is not exposed when the CRUD api is off')` on the surface where `EXPOSE_CRUD_API` applies.
- [x] **Step 2: Run and see them fail.** Expected: FAIL.
- [x] **Step 3: Implement** the action as the siblings are (`parsed()`, `crudService->bulk()`, `buildResponse()`), and the route.
- [x] **Step 4: Run the Controllers and Crud suites, `composer test:type-coverage`.** Expected: PASS, 100%. **Commit** `feat(core): POST /crud/bulk runs an operation over many records`.

### Task 6: Documentation and close

**Files:**
- Modify: `Modules/Core/docs/CRUD_SYSTEM.md`, `Modules/Core/docs/rag/MODULE.md`, `Modules/Core/README.md` (the config key), this plan

- [x] **Step 1: Document** the route, the four operations, the four statuses, the cap and the no-all-or-nothing rule in `CRUD_SYSTEM.md`; the Filament notification in the table documentation; the config key in the Core README.
- [x] **Step 2: Close the plan:** delivery status with the divergences, the `**Documented in:**` line, `status: completed`, every box resolved.
- [-] **Step 3: Ask the maintainer about a release** after the merge (last tag and `scripts/version.sh core --dry-run` first). Never release without a go-ahead. Not done here: the question belongs after the merge.

## Delivery status (2026-12-17): delivered

All six tasks are done; Task 6 Step 3 is `- [-]`: the release question belongs after the merge. The code is in `laracore` (branch `feat/bulk-operations`), phase 1 (Filament bulk actions) and phase 2 (the `POST /crud/bulk/{module}/{entity}` route, route name `crud.bulk`, also mounted on `/api/v1` behind `expose_api`). The Vue frontends are not part of this plan: the selection bar of `laraplate-ui` is planned at the stack root.

**Documented in:** `Modules/Core/docs/CRUD_SYSTEM.md` (section Writing many records), `Modules/Core/docs/rag/MODULE.md` (paragraph Writing many records), `Modules/Core/README.md` (`core.crud.bulk_max_ids`).

**Phase 2 replaced (2026-12-17):** the `POST /crud/bulk/{module}/{entity}` route delivered here was removed before it was ever pushed: the existing write routes take many records instead, see `2026-12-17-crud-write-routes-take-many-records.md`. Phase 1 (the Filament bulk actions and the outcome object) stands, and the divergences below that concern the route (`BulkRequestData`, the operation and `changes` fields, the id de-duplication) no longer apply.

**Divergences from the plan:**

- `BulkOutcomeTest` lives in `tests/Unit/Services/Crud/`, next to the other Crud unit tests, not in `tests/Unit/Crud/`.
- A shared `Services\Crud\BulkRefusal` maps the exceptions to an outcome for both the Filament actions and `CrudService::bulk()`, so the two surfaces classify a refusal the same way; the plan had the mapping inside the Filament trait.
- Bulk `delete` is the `/delete` route (permission `forceDelete`, delete for good), `inactivate` is the soft delete (`delete`) and `activate` the restore (`restore`).
- `activate`, `inactivate` and `delete` validate by the key only (`BulkRequestData::forRecord()` builds the single request on a `/delete/` url), because the single activate and inactivate routes would ask for the model's required fields.
- An unmapped fault of one record is reported and refused with a generic message on both surfaces, the loop goes on (the Filament side first rethrew it, which was worse than the stock actions; fixed after the final review).
- Ids are read as the model's key type, so `5` and `"5"` are one record, and `true` or `5.0` are refused with `422`.
- A bulk request above the cap, with an unknown operation or an `update` without `changes` is refused before any record is read (`422`).

**Deferred minors from the final review:** a server fault of the whole batch is a `200` of generic refusals (the spec has no status for it); the `authorizeIndividualRecords()` branch of the Filament action cannot report a denial because Filament filters the records first, and no action sets it today; a write that quietly does nothing (a listener returning false) is `not_found` in the API; a `changes` that fails validation is refused once per id instead of once up front; `changes.connection` can retarget a write when the request names no connection; the notification body is not checked in a browser.
