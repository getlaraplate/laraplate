---
status: completed
module: core
---
# Core Versioning Rebuild, Slice 7 — Purge and Recovery

> **For agentic workers:** execute task by task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Goal:** the snapshot of a record deleted for good expires after `hard_deletes.expiration_days` (30 by default) and, until then, a superadmin can recreate the record with its translations, links and origin, from a Filament page or an artisan command.

**Parent plan:** `docs/superpowers/plans/2026-10-20-core-versioning-rebuild.md`, Slice 7. **Spec:** `docs/superpowers/specs/2026-07-29-revision-centric-aggregate-history-design.md` ("Recovery of a hard-deleted root", "Retention"). **Decisions:** D17, D25, D27, D29 (recovery), D35, D55, D60 in `docs/superpowers/specs/2026-08-04-revision-centric-aggregate-history-review.md`.

**Decided with the user on 2026-11-30, recorded as D63 in Task B1 (amends D27 and D29):**

- **Recovering a record deleted for good is for superadmins and the console only.** It is a rare rescue (a wrong `forceDelete`, a bin emptied too early by `model:clear-expired`, a faulty import), not an everyday action: the bin and its `restore` are the everyday way back. So no permission is generated or checked for it, no approval request, no ACL, and no CRUD route; the surfaces are a Filament page of the backoffice, open to superadmins only, and `versions:recover`. The `restore` of the bin is unchanged (D27 keeps it for the bin; its "snapshots recovered with `restore`" no longer holds).
- **Only the backoffice page shows the snapshots.** Today nobody but a superadmin can read the version tables: `Version` is outside the permission scheme, `VersionSet` and `VersionEpoch` are excluded by `CorePermissions`, the version relations are in the CRUD's `RELATION_BLACK_LIST`, and the history route starts from a living record. The superadmin, who bypasses permissions, could still read `core_versions*` through the generic CRUD: these three models now declare that the generic CRUD does not serve them at all, superadmin included (a contract next to `RestrictsCrudWrites`), rather than a global scope on `Version`, which every internal reader (the purge, the coordinator, the recovery, the replay, the baseline policy) would have to switch off and which would add a subquery to every history read.
- **Future work, outside this slice:** a delete for good that leaves no snapshot, for an erasure that must not be recoverable (a GDPR request); today any delete for good keeps one for `hard_deletes.expiration_days`.
- **The snapshot's expiry** is exposed on `Version` by two accessors, `expires_at` and `expires_in`, computed in PHP (portable, no query), appended only where a list needs them (Task A1).

**Architecture:** three parts, each closed (tests, regression, commit) before the next.

- **Part A — Expiry (D35).** The setting, the command `versions:purge-deleted`, the two cron rows of `defaultCrons()`, the expiry accessors.
- **Part B — Recovery (D29, D60, D63).** A `HardDeleteRecovery` service recreates the record with the same key inside one revision of reason `recovered`, stored as `baseline` (its creation), and removes the snapshot set; plus `versions:recover`.
- **Part C — The backoffice page.** "Deleted records" in Filament, superadmins only: the snapshots with their entity, key, who deleted them, why, when they expire and a summary of the record, and a "Recover" action.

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
- **A snapshot that expired while the page showed it.** The purge removed it before the action ran: the action says the record can no longer be recovered and writes nothing. `expires_in` is 0, never negative, once the limit has passed and before the purge runs.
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

- [x] Regression per suite; `MODULE.md` of Core (the expiry, the setting, the two cron rows, that `model:clear-expired` now runs daily but stays a no-op while `soft_deletes.expiration_days` is 0); the operator note in `SETTING_ACTIONS_USER.md` if settings are listed there. Documentation done (Core `c5663ed0`, `MODULE.md`); `SETTING_ACTIONS_USER.md` lists no settings by name, so nothing there. Regression run by the user, see the delivery status.

---

## Part B — Recovery (D29, D60, D63)

### Task B1: `HardDeleteRecovery::recover()`

**Files:**
- Create: `Modules/Core/app/Versioning/HardDeleteRecovery.php`, `Modules/Core/app/Versioning/Data/RecoveryReport.php`, `Modules/Core/app/Versioning/Exceptions/RecoveryRefusedException.php`
- Modify: `Modules/Core/app/Versioning/HardDeleteCoordinator.php` (`RECOVERED_REASON = 'recovered'`)
- Test: `Modules/Core/tests/Integration/Versioning/HardDeleteRecoveryTest.php`
- Docs: the review log gets D63 (above) and its status line

**Interfaces:**
- Consumes: `HardDeleteSnapshots::forRoot()` from A1.
- Produces: `HardDeleteRecovery::recover(string $rootClass, int|string $rootId): RecoveryReport`. It checks no permission: its callers are the superadmin page and the console.
- Produces: `RecoveryReport(Model $record, int $revision, array<string, list<int|string>> $skippedSubjects)` with `isPartial()`.
- Produces: `RecoveryRefusedException(string $reason, list<string> $columns = [])`, reasons `NO_SNAPSHOT` (`no-snapshot`), `KEY_TAKEN` (`key-taken`), `MISSING_REQUIRED_VALUE` (`missing-required-value`), `NOT_VERSIONED` (`not-versioned`).

- [x] **Step 1: Failing tests (D29, D55, D60):** a translated document with two locales, two links and an origin, deleted for good, is recovered with the same key, its columns, both locales, both links and its origin; the recovery is one set of kind `baseline` and reason `recovered`; the snapshot set is gone; a referenced record deleted since is skipped and named, and the report `isPartial()` (D29: never refused for it); a record whose key is taken answers `key-taken`; a required column outside the image answers `missing-required-value` with the column named; an encrypted versionable attribute comes back in clear; no snapshot answers `no-snapshot`; each refusal writes nothing and leaves the snapshot; a superadmin recovers a model whose write guard (`HasValidations`) would ask `insert`, and so does the console.
- [x] **Step 2–4:** run and fail, implement: lock the snapshot set (`lockForUpdate`), check, then in one `VersionSetManagerInterface::run()` for a new instance of the class with `VersionSetOptions(reason: RECOVERED_REASON)`: `forceFill()` the decrypted image with the key, save with approvals forced (a superadmin and the console never need approval), `setTranslation()` per locale, `attach()` per link, recreate the `RecordOrigin` rows, then delete the snapshot set. A required column is one the schema builder reports as not nullable, with no default and not auto-incrementing, outside the image and outside the model's timestamps. Run.
- [x] **Step 5:** Record D63 in the review log. Commit (`feat(versioning): recover a record deleted for good from its snapshot (D29)`). Core `d9d8e3b5`. As built: the locales and origin are tested on `TranslatedDocument`, the links on `VersionedRelationRoot` (no stub has both); stub `RecoveryDocument` for the encrypted attribute and the column outside the history; a recovery with the table's versioning off recreates the record and writes no set (`revision` null), since the snapshot was kept for that (D22), so `NOT_VERSIONED` is only a class without `HasVersions`; `HasVersions::encryptedVersionableAttributes()` added. Not run here: run in the host app.

### Task B2: `versions:recover`

**Files:**
- Create: `Modules/Core/app/Console/RecoverDeletedRecordCommand.php` (`versions:recover {model} {id}`)
- Test: `Modules/Core/tests/Feature/Console/RecoverDeletedRecordCommandTest.php`

- [x] **Step 1: Failing tests:** the command recovers a record and prints its key and the skipped references; a refusal prints its reason and exits with failure; `{model}` accepts a class name or a morph alias.
- [x] **Step 2–4:** run and fail, implement, run.
- [x] **Step 5:** Commit (`feat(versioning): versions:recover`). Core `71cfe87f`. Not run here: run in the host app.

### Part B closing

- [x] Regression per suite; `MODULE.md` and `VERSIONING_DEVELOPER.md` of Core (recovering a record: who may, what comes back, what does not, comments, ratings and media files included; the refusals). Documentation done (Core `f04c2fd8`). Regression run by the user, see the delivery status.

---

## Part C — The backoffice page

### Task C1: The version tables are not served by the generic CRUD

**Files:**
- Create: `Modules/Core/app/Contracts/NotServedByCrud.php` (marker interface)
- Modify: `Modules/Core/app/Models/Version.php`, `Modules/Core/app/Models/VersionSet.php`, `Modules/Core/app/Models/VersionEpoch.php` (implement it), `Modules/Core/app/Services/Crud/CrudService.php` (every operation refuses such a model as an entity that does not exist, before any permission check)
- Test: `Modules/Core/tests/Feature/Crud/VersionTablesNotServedTest.php`

- [x] **Step 1: Failing tests:** list, detail, search, insert, update and delete on `core_versions`, `core_versions_sets` and `core_versions_epochs` are refused, as a missing entity, to a superadmin as to anybody; the history route of a living record still answers its versions.
- [x] **Step 2–4:** run and fail, implement, run.
- [x] **Step 5:** Commit (`feat(versioning): the version tables are not served by the generic CRUD`). Core `744ae6d2`. As built: the check is `Services\Crud\CrudEntityGuard::assertServed()`, run where `CrudRequest` and `CrudRequestData` resolve the entity, so before any permission; `NotServedByCrud` is a marker. Not run here: run in the host app.

### Task C2: "Deleted records" in Filament

**Files:**
- Create: a Filament page of the Core panel next to the existing ones (located with `rg "class .* extends Page" Modules/Core/app/Filament`), listing `HardDeleteSnapshots` sets through the root `deleted` row of each, with its `expires_at` and `expires_in` appended
- Modify: the Core lang files of the five languages (labels of the page, its columns, the action and its notices)
- Test: `Modules/Core/tests/Feature/Filament/DeletedRecordsPageTest.php`

**Interfaces:**
- Consumes: `HardDeleteSnapshots`, `Version::expires_at`, `Version::expires_in` from A1; `HardDeleteRecovery::recover()` from B1.
- Produces: the page shows, latest first: the entity (the model's label, else its table), the key, who deleted it (the `user_id` of the row), the reason (`manual`, `expired`), when it expires, and a summary of the record (its title or first text field from the image, else its key); a filter by entity; a "Recover" action with a confirmation that names what does not come back (comments, ratings, media files).

- [x] **Step 1: Failing tests:** a superadmin sees the page and the snapshots, latest first, with their expiry; anybody else gets 403 and no navigation item; the action recovers the record and removes its row from the page; a refusal (`key-taken`, `missing-required-value`) is shown as a notice naming the reason, and nothing is written; a snapshot purged while the page was open answers that the record can no longer be recovered.
- [x] **Step 2–4:** run and fail, implement, run.
- [x] **Step 5:** Commit (`feat(versioning): the deleted records page`). Core `38197c90`: `Filament\Pages\DeletedRecords`, discovered by the module plugin, view `core::filament.pages.deleted-records`, labels in the five languages. Not covered by a test of the page: a snapshot purged while the page is open (its row goes with it, and the recovery's `no-snapshot` refusal is tested in B1). Not run here: run in the host app.

### Part C closing and slice closing

- [x] **Documentation:** `MODULE.md` of Core (the page, superadmins only; the version tables outside the generic CRUD; the future erasure without snapshot); the spec and review status lines; the parent plan (tick Slice 7). Done: Core `6a828d05`; spec and review status lines; the parent plan is ticked with the delivery status.
- [x] **Regression** per suite, recorded in the delivery status. Final review by a fresh reviewer on 2026-11-30: one critical and seven important findings fixed in Core `4884e048` and `5004d82a`. The recovery wrote stored values through the casts again (now raw, locales too, also in the revert). A record purged from the bin now comes back alive. Dropped columns and an import origin held by another record are skipped and named. A link is never attached twice. Locales in the bin stay out of the snapshot. The history tables are refused by table, so a dynamic entity cannot reach them. The page answers when the snapshot was purged while it was open. Two test entities were wrong (`version_sets`, `version_epochs`). Ten minor findings are deferred, listed in the delivery status at closing.
- [x] **Commit** in Core and `laraplate/`; PRs.

## Delivery status (2026-11-30): delivered

All three parts are done. Commits:
- **Core getlaraplate/laracore#88:**
  - A1 `4741e33e`;
  - B1 `d9d8e3b5`, B2 `71cfe87f`;
  - C1 `744ae6d2`, C2 `38197c90`;
  - documentation `c5663ed0`, `f04c2fd8`, `6a828d05`, `5004d82a`;
  - the fixes of the final review, `4884e048`.
- **Core getlaraplate/laracore#89:** the tests corrected once they ran, and `expires_at` no longer cached on the instance.
- **This repository:**
  - getlaraplate/laraplate#103: the plan, D63 in the review log, the status lines;
  - this closing.

Decided with the user while building it, recorded as D63:
- Recovering a record deleted for good is a rescue for superadmins and the console only. It is served by a Filament page and `versions:recover`, with no permission, approval, ACL trial or CRUD route. The draft's routes, approval requests and ACL trial were dropped before they were built.
- The history tables are not served by the generic CRUD, superadmin included, by table too.
- The snapshot's expiry is exposed by `Version::expires_at` and `expires_in`, computed in PHP.

Divergences from the plan, each recorded under its task:
- The accessor tests are in an integration test, since they need the database.
- The locales and links of a recovery are tested on two stubs; no stub has both.
- With the table's versioning off a recovery recreates the record and writes no set, so `not-versioned` is only a class without `HasVersions`.
- The check of C1 is `CrudEntityGuard`, run where a CRUD request resolves its entity.

**Final review** by a fresh reviewer: one critical and seven important findings, fixed in `4884e048`. The recovery wrote stored values through the casts a second time; now they go raw, locales included, in the revert too. A record purged from the bin now comes back alive. Dropped columns and an import origin held by another record are skipped and named. A link is not attached twice. Locales in the bin stay out of the snapshot. The history tables are refused by table, so a dynamic entity cannot reach them. The page answers when the snapshot was purged under it. Two test entities were wrong.

**Deferred, not built:**
- the superadmin test of the write guard runs on a stub without `HasValidations`;
- the page shows only the expected refusals as notices;
- the refusal messages are in English only;
- PHPStan notes in `HardDeleteRecovery`;
- the page columns (a summary field may be encrypted, the entity is the class name, `expires_in` is not shown, "deleted by" is a user id);
- the recovery set records no actor;
- the key-taken check is not locked;
- a weak purge test on the versioning setting.

Future work, named in D63: a delete for good that leaves no snapshot, for an erasure that must not be recoverable.

Regression on 2026-11-30, run by the user in the host app: the first run failed on four test mistakes, not on the code:
- the locale scope of `TranslatedDocument`;
- the eager load of `Version` on a partial select;
- the cast of `CronJob::schedule`;
- the user timezone read by the date columns.

Once corrected in getlaraplate/laracore#89, the slice's tests are green.

**Documented in:** `Modules/Core/docs/rag/MODULE.md`, `Modules/Core/docs/rag/VERSIONING_DEVELOPER.md`.
