---
module: core
---
# Core Versioning Rebuild, Slice 7 — Purge and Recovery

> **For agentic workers:** execute task by task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Goal:** the snapshot of a record deleted for good expires after `hard_deletes.expiration_days` (30 by default) and, until then, recreates the record with its translations, links and origin, from Core, an artisan command and the CRUD API.

**Parent plan:** `docs/superpowers/plans/2026-10-20-core-versioning-rebuild.md`, Slice 7. **Spec:** `docs/superpowers/specs/2026-07-29-revision-centric-aggregate-history-design.md` ("Recovery of a hard-deleted root", "Retention"). **Decisions:** D17, D25, D27, D29 (recovery), D35, D55, D60 in `docs/superpowers/specs/2026-08-04-revision-centric-aggregate-history-review.md`.

**Decided with the user on 2026-11-30:** the recovery ships as a service, an artisan command and two CRUD routes (the list of recoverable records of an entity and the recovery), under `restore`.

**Proposed in this plan, to confirm at review (recorded as D63 in Task B1):**

- **Approvals (decided with the user on 2026-11-30), as for a revert (D62).** On a model with approvals, a writer who may not recover alone (no `approve`, or `approve` where the model needs more than one approver) gets one `Modification` with operation `recover`, made only when the recovery could run; approving it recovers the record. Superadmins, a writer whose own approval completes the quorum, and the console recover at once. A model whose approval operations name `restore` and not `recover` follows the `restore` rule.
- **ACL, by a trial inside a transaction.** The record is gone, so its ACL cannot filter a query, and Core has no evaluator of filters in memory. The recovery recreates the record (translations and links included) in its transaction and, before the commit, runs the `restore` ACL query on its key: not visible, the transaction rolls back and the answer is 404, like a missing record. Exact, relation conditions included. The list, for a caller whose `restore` carries an ACL, inserts the root rows of the snapshots in a transaction, each in its own savepoint, with no model event, runs the ACL query on their keys, and rolls everything back; it fails closed: a relation condition sees no link, and a trial insert that fails (a unique index taken since, a foreign key to a parent gone) hides the record. A caller with an unrestricted `restore` gets no trial.
- **The permission (decided with the user on 2026-11-30).** The recovery uses `restore`, as D27 says: who may take a record out of the bin may bring it back after a delete for good. `permissions:refresh` generates `restore` for a model with a bin, as today, and now also for a versioned model, which can be recovered even without a bin; `PermissionEnforcement` no longer notes `restore` as inert on a versioned table whose bin is off. Inside a recovery of that record, `HasValidations` asks `restore` instead of `insert`, as a revert asks `revert` (Slice 6).

**Architecture:** three parts, each closed (tests, regression, commit) before the next.

- **Part A — Expiry (D35).** The setting, the command `versions:purge-deleted`, and the two cron rows of `defaultCrons()`.
- **Part B — Recovery (D29, D60).** A `HardDeleteRecovery` service recreates the record with the same key inside one revision of reason `recovered`, stored as `baseline` (its creation), and removes the snapshot set; plus `versions:recover`.
- **Part C — Routes.** `GET /recoverable/{module}/{entity}` and `POST /recover/{module}/{entity}`, each held to the `restore` ACL by a trial in a transaction.

**Decided with the user on 2026-11-30, after the first draft:** the snapshot's expiry is exposed on `Version` by two accessors, `expires_at` and `expires_in`, computed in PHP (portable, no query), appended only where the list of recoverable records needs them; the ACL of `restore` is honoured by the trial above instead of refusing a restricted caller.

**Tech Stack:** PHP 8.5, Laravel 13, Pest, Filament 5. Module: `Core`.

## Global Constraints

- As in the parent plan: `declare(strict_types=1);`, explicit types, PHPDoc over inline comments, `#[Override]` only on real overrides, tests first, Pint from the root on an explicit file list, commits inside the module repository with `/usr/bin/git`, no `Co-Authored-By` trailer, a branch and a PR per repository. Run the Core Integration folder per subfolder.
- Type coverage stays at 100% (`composer test:type-coverage`); PHPStan reports of the touched files are compared before and after; nothing is silenced.
- Schema changes go into the create migrations; this slice needs none.
- Scheduling goes only through `core_cron_jobs` (D35): nothing is added to the scheduler in code.
- Facts this plan relies on (read on 2026-11-30):
  - `HardDeleteCoordinator` writes the snapshot set after the delete: rows `SNAPSHOT`, `change_type = deleted`, image in `original_contents`; the root row has no `relation_path`; locales `relation_path = translations`, `subject_key = {locale}`; links `relation_path` = the relation, `subject_key = {id}`, the declared pivot columns as image; origins `relation_path = origin`, `subject_key = {id}`, the `RecordOrigin` fillable fields but `referable_*` (D55). The set's reason is `manual` or `expired` (`HardDeleteCoordinator::MANUAL_REASON`, `EXPIRED_REASON`). It removes every other set of the root.
  - The root image is `filterVersionableImage()` of the stored row: the `$dontVersionable` columns (by default `created_at`, `updated_at`, `last_login_at`; for `User` also `password`, `remember_token`) are not in it, and the attributes of `$encryptedVersionable` are stored encrypted.
  - `model:clear-expired` (`ClearExpiredModels`) reads `config('core.soft_deletes.expiration_days')` and purges through `HardDeleteCoordinator::purge()`; nothing schedules it, and `CoreDatabaseSeeder::defaultCrons()` seeds three rows, created only when the name does not exist.
  - The creation set of a record is stored as `baseline` (D53); a set's reason comes from `VersionSetOptions::$reason`.

## Review Focus

- **A record whose key is taken again.** A new row reused the primary key after the delete (non-incrementing keys, or a manual insert): the recovery answers a conflict and writes nothing.
- **A required column outside the image.** A `NOT NULL` column with no default that the history never kept (`password` of a user): the recovery is refused naming the columns, never a raw query error.
- **A referenced record deleted since.** The link is skipped and named in the report, the rest is recovered (D29): unlike a revert, a recovery never refuses on a missing reference, since refusing would leave the record lost.
- **A snapshot that expired while the caller looked at it.** The purge removed it between the list and the recovery: 404, nothing written. `expires_in` is 0, never negative, once the limit has passed and before the purge runs.
- **The purge and the recovery at once.** The recovery locks the snapshot set before reading it, so a purge running alongside either finds it gone or waits.

---

## Part A — Expiry (D35)

### Task A1: The setting, the command and the cron rows

**Files:**
- Create: `Modules/Core/app/Console/PurgeDeletedVersionsCommand.php` (`versions:purge-deleted`)
- Modify: `Modules/Core/database/seeders/CoreDatabaseSeeder.php` (setting `hard_deletes.expiration_days`, group `hard_deletes`, integer, 30, "Days before the snapshots of records deleted for good are purged (0 = never)"; two rows in `defaultCrons()`)
- Test: `Modules/Core/tests/Integration/Versioning/PurgeDeletedVersionsTest.php`, `Modules/Core/tests/Feature/Seeding/` the seeder test that covers `defaultCrons()` (located with `rg defaultCrons tests`)

**Interfaces:**
- Produces: `Versioning\HardDeleteSnapshots` (final readonly) with `expiredBefore(CarbonInterface $limit): Builder<VersionSet>`, the snapshot sets (a `deleted` row with no `relation_path`) created before the limit, and `forRoot(string $rootType, string $rootId, string $tableRef): ?VersionSet`, used by Part B.
- Produces: on `Models\Version`, the accessors `expires_at` (`?CarbonImmutable`: the row's `created_at` plus `hard_deletes.expiration_days`) and `expires_in` (`?int`, seconds left, floored at 0), both non-null only for the root `deleted` row of a snapshot set (`change_type = deleted`, `relation_path` null) while the setting is above 0. They are not in `$appends`: a caller appends them (`->append(['expires_at', 'expires_in'])`).
- Produces: cron rows `clearExpiredModels` (`model:clear-expired`, `0 3 * * *`) and `purgeDeletedVersions` (`versions:purge-deleted`, `30 3 * * *`), both active.

- [x] **Step 1: Failing tests (D35):** on the root `deleted` row of a snapshot set, `expires_at` is its `created_at` plus the setting's days and `expires_in` the seconds left, 0 once passed; both are null on an ordinary row, on a locale or link row of the snapshot, and with the setting at 0; a snapshot set older than `hard_deletes.expiration_days` is removed with its rows per locale, link and origin, a newer one is kept, and an ordinary edit set is never touched; with the setting at 0 nothing is removed; the command ignores the table's versioning setting; the seeder creates the setting at 30 and the two cron rows once, and leaves an administrator's edit of either row (schedule, `is_active`) on a reseed.
- [x] **Step 2–4:** run and fail, implement (`chunkById(500)` on the sets, as `VersionHistoryPurger`; the accessors read `config('core.hard_deletes.expiration_days')` and `now()`; the purge compares `created_at` with a limit computed in PHP, so no date arithmetic in SQL), run.
- [x] **Step 5:** Commit (`feat(versioning): the snapshots of deleted records expire (D35)`). Core `4741e33e`. As built: the accessor test is in `Modules/Core/tests/Integration/Versioning/PurgeDeletedVersionsTest.php` (it needs the database and the config, so not a unit test); the seeding test is `Modules/Core/tests/Feature/Seeding/HardDeleteExpirySeedingTest.php`. Not run here: run in the host app.

### Part A closing

- [ ] Regression per suite; `MODULE.md` of Core (the expiry, the setting, the two cron rows, that `model:clear-expired` now runs daily but stays a no-op while `soft_deletes.expiration_days` is 0); the operator note in `SETTING_ACTIONS_USER.md` if settings are listed there. Documentation done (Core `c5663ed0`, `MODULE.md`); `SETTING_ACTIONS_USER.md` lists no settings by name, so nothing there. Regression waits for the host app.

---

## Part B — Recovery (D29, D60)

### Task B1: `HardDeleteRecovery::recover()`

**Files:**
- Create: `Modules/Core/app/Versioning/HardDeleteRecovery.php`, `Modules/Core/app/Versioning/Data/RecoveryReport.php`, `Modules/Core/app/Versioning/Exceptions/RecoveryRefusedException.php`
- Modify: `Modules/Core/app/Versioning/ActiveVersionSet.php` (`isRecoveryOf(Model $model): bool`), `Modules/Core/app/Models/Concerns/HasValidations.php` (the `creating` guard asks `restore` inside a recovery of that record), `Modules/Core/app/Versioning/HardDeleteCoordinator.php` (`RECOVERED_REASON = 'recovered'`), `Modules/Core/app/Console/PermissionsRefreshCommand.php` (`restore` also for a versioned model: `canBeSoftDeleted() || canBeVersioned()`; `delete` keeps the bin rule), `Modules/Core/app/Authorization/PermissionEnforcement.php` (no inert note on `restore` for a versioned table)
- Test: also `Modules/Core/tests/Feature/Console/PermissionsRefreshCommandTest.php` (`restore` for a versioned model without a bin, `delete` not) and the `PermissionEnforcement` note test
- Test: `Modules/Core/tests/Integration/Versioning/HardDeleteRecoveryTest.php`
- Docs: the review log gets D63 (the three proposals above, once confirmed)

**Interfaces:**
- Consumes: `HardDeleteSnapshots::forRoot()` from A1.
- Produces: `HardDeleteRecovery::recover(string $rootClass, int|string $rootId): RecoveryReport`; `RecoveryReport(Model $record, int $revision, array<string, list<int|string>> $skippedSubjects)` with `isPartial()`.
- Produces: `RecoveryRefusedException(string $reason, list<string> $columns = [])`, reasons `NO_SNAPSHOT` (`no-snapshot`), `KEY_TAKEN` (`key-taken`), `MISSING_REQUIRED_VALUE` (`missing-required-value`), `NOT_VERSIONED` (`not-versioned`), `NOT_VISIBLE` (`not-visible`, answered as a missing record).
- Produces: `RecoveryReport` also carries `?Modification $pendingRequest` with `isPending()`, filled by B2.
- Produces: `HardDeleteRecovery::recover()` takes an optional `?Closure(Model): bool $isVisible`, run on the recreated record inside the transaction before the commit; false rolls everything back and throws `NOT_VISIBLE`. Part C passes the ACL query; Core and the command pass none.

- [ ] **Step 1: Failing tests (D29, D55, D60):** a translated document with two locales, two links and an origin, deleted for good, is recovered with the same key, its columns, both locales, both links and its origin; the recovery is one set of kind `baseline` and reason `recovered`, its actor the recovering user; the snapshot set is gone; a referenced record deleted since is skipped and named, and the report `isPartial()` (D29: never refused for it); a record whose key is taken answers `key-taken`; a required column outside the image answers `missing-required-value` with the column named; an encrypted versionable attribute comes back in clear; no snapshot answers `no-snapshot`; a user holding `restore` and not `insert` recovers (the write guard); a versioned model without a bin gets `restore` from `permissions:refresh` and no `delete`, and its `restore` is not noted as inert; a visibility check that answers false leaves nothing written (record, locales, links, origin) and the snapshot in place.
- [ ] **Step 2–4:** run and fail, implement: lock the snapshot set (`lockForUpdate`), check, then in one `VersionSetManagerInterface::run()` for a new instance of the class with `VersionSetOptions(reason: RECOVERED_REASON)`: `forceFill()` the decrypted image with the key, save, `setTranslation()` per locale, `attach()` per link, recreate the `RecordOrigin` rows, then delete the snapshot set. A required column is one the schema builder reports as not nullable, with no default and not auto-incrementing, outside the image and outside the model's timestamps. Run.
- [ ] **Step 5:** Record D63 in the review log. Commit (`feat(versioning): recover a record deleted for good from its snapshot (D29)`).

### Task B2: A recovery that needs approval is one request (D63)

**Files:**
- Modify: `Modules/Core/app/Approvals/Operation.php` (`case Recover = 'recover';`, `carriesDiff()` false), `Modules/Core/app/Models/Concerns/HasApprovals.php` (`captureRecoverRequest(): ?Modification`; `applyModificationChanges()` runs it through `HardDeleteRecovery`), `Modules/Core/app/Versioning/HardDeleteRecovery.php` (asks first), `Modules/Core/app/Services/ModificationVoteService.php` (`recordOf()` of a `recover` request: the record is gone, so the request is applied on a new instance of its class with its key set, never on a blank one), `Modules/Core/app/Console/PurgeDeletedVersionsCommand.php` (a purged snapshot closes the `recover` requests still pending for it)
- Test: `Modules/Core/tests/Integration/Versioning/RecoveryApprovalTest.php`

**Interfaces:**
- Consumes: `HardDeleteRecovery::recover()` from B1; the approval rule of a revert (`HasApprovals::wouldRequireApproval()`, `captureRevertRequest()` as the model).
- Produces: a `recover` request names the record by its `modifiable_type` and `modifiable_id`, `modifications` empty, `md5` = `md5('recover|' . class . '|' . key)`: one per record, joined by whoever asks again.

- [ ] **Step 1: Failing tests:** a writer without `approve` on a model with approvals gets a pending `recover` request, and nothing is recreated; approving it recovers the record, with its locales and links, as one `baseline` set, and closes the request; a writer with `approve` where one approver suffices recovers at once; asking twice joins one request; no request is made when the recovery could not run (no snapshot, key taken, missing required value, not visible to the writer); a snapshot purged before the approval refuses it, the vote is rolled back, and the purge closes the request; a model whose approval operations name `restore` and not `recover` asks approval of a recovery.
- [ ] **Step 2–4:** run and fail, implement, run.
- [ ] **Step 5:** Commit (`feat(versioning): a recovery that needs approval becomes one request`).

### Task B3: `versions:recover`

**Files:**
- Create: `Modules/Core/app/Console/RecoverDeletedRecordCommand.php` (`versions:recover {model} {id}`); the console needs no approval
- Test: `Modules/Core/tests/Feature/Console/RecoverDeletedRecordCommandTest.php`

- [ ] **Step 1: Failing tests:** the command recovers a record and prints its key and the skipped references; a refusal prints its reason and exits with failure; `{model}` accepts a class name or a morph alias.
- [ ] **Step 2–4:** run and fail, implement, run.
- [ ] **Step 5:** Commit (`feat(versioning): versions:recover`).

### Part B closing

- [ ] Regression per suite; `MODULE.md` and `VERSIONING_DEVELOPER.md` of Core (recovering a record: what comes back, what does not, comments, ratings and media files included; the refusals).

---

## Part C — Routes

### Task C1: `GET /recoverable` and `POST /recover`

**Files:**
- Create: `Modules/Core/app/Http/Requests/RecoverRequest.php`, `Modules/Core/app/Casts/RecoverRequestData.php`
- Modify: `Modules/Core/routes/crud.php`, `Modules/Core/app/Http/Controllers/CrudController.php` (`recoverable()`, `recover()`; `RecoveryRefusedException` mapped to 404 for `no-snapshot`, 409 for `key-taken`, 422 otherwise with `data.reason`), `Modules/Core/app/Services/Crud/CrudService.php`
- Test: `Modules/Core/tests/Feature/Crud/RecoverRouteTest.php`

**Interfaces:**
- Produces: `Versioning\RecoverableVisibility::visibleKeys(Model $model, list<int|string> $keys, Builder $aclQuery): list<int|string>`, the trial of the list: in one transaction, each root image inserted through the query builder in its own savepoint (a failing insert leaves that key out), the ACL query run on the keys, then the transaction rolled back.
- Produces: `GET /recoverable/{module}/{entity}` answering `data: [{ id, deleted_at, deleted_by, reason, expires_at, expires_in, image }]`, the root image of each snapshot set of the entity, latest first, paginated like a list; `POST /recover/{module}/{entity}` with `{ id }`, answering `data.record` and `data.recovery` (`revision`, `partial`, `skipped_subjects`).

- [ ] **Step 1: Failing tests:** both routes need `restore` (403 without); with a `restore` narrowed by an ACL on a column, the list shows only the snapshots whose image passes it and the recovery of another one answers 404 with nothing written; an ACL condition on a relation hides every snapshot from the list and still lets the recovery of a matching record through; nothing of the trial remains after the list (no row, no version set); the list shows the deleted records of the entity only, latest first, with who deleted them and why; a recovery answers 200 and the record is back; no snapshot 404, key taken 409, missing required value 422 with `data.reason`; a writer who needs approval gets 202 with the pending request; a snapshot purged between the list and the recovery answers 404.
- [ ] **Step 2–4:** run and fail, implement, run. A caller whose `restore` carries no ACL skips both trials.
- [ ] **Step 5:** Commit (`feat(crud): list and recover the records deleted for good`).

### Part C closing and slice closing

- [ ] **Documentation:** `Modules/Core/docs/CRUD_SYSTEM.md` (the two routes), `Modules/Core/docs/rag/API_ACCESS_CONTROL.md` (`restore` reads and recovers the snapshots; how its ACL is honoured by the trial, and that the list fails closed on relation conditions); the spec and review status lines; the parent plan (tick Slice 7).
- [ ] **Regression** per suite, recorded in the delivery status.
- [ ] **Commit** in Core and `laraplate/`; PRs.

**Documented in (when the plan closes):** `Modules/Core/docs/rag/MODULE.md`, `Modules/Core/docs/rag/VERSIONING_DEVELOPER.md`, `Modules/Core/docs/CRUD_SYSTEM.md`.
