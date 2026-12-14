---
status: completed
created_on: 2026-10-22
module: core
---
# Core Version Actor Resolution Implementation Plan

> **For agentic workers:** execute task by task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Status:** Completed 2026-12-14. See the delivery status at the end.

**Goal:** A version row is attributed to the explicit actor of its version set, else the signed-in user, else the system service account, else nobody.

**Spec:** `docs/superpowers/specs/2026-10-22-core-version-actor-resolution-design.md`.

**Architecture:** One resolver class in Core's versioning namespace. `VersionChange` and `HasVersionedRelations` call it instead of reading the model attribute directly, and the version row takes the same value as the set's `actor`. Names and signatures are confirmed in Task 1 against the rebuilt code, which this plan cannot see yet.

**Tech Stack:** PHP 8.5, Laravel 13, Pest. Modules: `Core`; `ERP`, `CMS`, `MES`, `SAO` only if the audit of Task 1 finds a model that needs a change.

## Global Constraints

- As in the rebuild plan: `declare(strict_types=1);`, explicit types, braces on every control structure, PHPDoc over inline comments, `#[Override]` only on real overrides, tests first, Pint from the root on an explicit file list (`.ai/rules/modules.md`), commits inside each module repository, `/usr/bin/git`.
- No data migration: the rebuild discards the existing history (its decision D12).
- Tests run with `php artisan test --compact <path>` from `laraplate/`.

---

### Task 1: Re-baseline on the rebuilt code

**Files:**
- Read: `Modules/Core/app/Models/Concerns/HasVersions.php`, `HasVersionedRelations.php`
- Read: `Modules/Core/app/Versioning/VersionWriter.php`, `ActiveVersionSet.php`, `VersionSetManager.php`, `Data/VersionChange.php`, `Data/VersionSetOptions.php`
- Modify: this plan, with the findings

- [x] **Step 1: Confirm the rebuild is closed.** Every slice of `2026-10-20-core-versioning-rebuild.md` is ticked and the plan carries its delivery status. If not, stop.
- [x] **Step 2: Re-read the files above.** Note in this plan where a fact in the spec's "What the code does today" no longer holds.
- [x] **Step 3: Audit the models.** List every class that uses `HasVersions`, whether it has a `user_id` attribute and what that attribute means. Record the table here. Decide the first open point of the spec (model attribute as opt-in, or removed) and write the decision here.
- [x] **Step 4: Check impersonation.** Find how an impersonating session sets the signed-in user and record whether the author is the impersonator or the impersonated. Settle the fourth open point of the spec. Starting points: `Modules/Core/app/Models/User.php` (`isImpersonated()`, `getImpersonator()`, the `Lab404\Impersonate` trait), `ImpersonateUserAction`, `LeaveImpersonationAction`, the events `UserImpersonated` and `UserLeftImpersonation`. Record here which user `auth()->user()` returns during an impersonation and where the real user is read from; Task 5 builds on it.

**Findings of Task 1 (2026-12-14).**

- **Step 1.** The rebuild plan has every step ticked (61 of 61) and its code is in Core v2.10.0 (`VersionSetManager`, `ActiveVersionSet`, `VersionWriter`, `RevisionReverter`). It has no `## Delivery status` section: a documentation gap of that plan, not a blocker of this one. Ruling: go on; the gap is reported to the maintainer.
- **Step 2.** Every statement of the spec's "What the code does today" still holds: `HasVersions::getVersionUserId()` reads the model attribute named by `getUserForeignKeyName()`; `VersionChange::forModel()` takes `$userId ?? resolveUserId($model)`; `VersionWriter::write()` fills the version row's user from `$change->userId`, whatever the set's actor is (`ActiveVersionSet::versionSet()` stores `options->actorId()` on the set only); `getUserForeignKeyName()` is both the model attribute and the table column. Nobody overrides it outside `tests/Stubs/FakeVersionedModel.php`. Callers of `getVersionUserId()`: `HasVersions` (three set openings), `OpensRevisionOnMutation`, `RecordsChangesOnOwner` (two), `RecordsMembershipOnRoot`, `RevisionReverter`; the contract is `IVersionedModel::getVersionUserId()`.
- **Step 3, audit.** Every model of every module extends `Overrides\Model`, which uses `HasVersions`, so the audit looked at the tables with a `user_id` column:

| Model | `user_id` means | Versioned |
|---|---|---|
| `CMS\Contributor` | the user the contributor belongs to (not an editor) | yes |
| `Core\ImportSession` | the user who started the import | yes (per-table setting) |
| `Core\MediaDraft` | the owner of the draft | yes (per-table setting) |
| `CMS\Comment`, `CMS\ContentRating` | the commenter or rater | never (`INeverVersionedModel`) |
| `Core\Passkey` | the owner (vendor base class) | no `HasVersions` |

  No Shop auction override of `getVersionUserId()` exists yet, so Task 6 Step 1 has nothing to remove. **Ruling (first open point):** the model attribute goes, with no opt-in. A `Contributor` edited by an editor is attributed today to the contributor's own user, which is the defect the spec names; no model was found that relied on the attribute for the right reason. Cost if wrong: a future model that wants a declared editor attribute needs an explicit actor on its set, which is the supported way. **Ruling (second open point):** `getUserForeignKeyName()` keeps only the job of naming the table column; `getVersionUserId()` keeps its name and contract and delegates to the resolver, so no caller changes. **Ruling (third open point):** the system account is the user whose username is `config('permission.users.system')`, looked up through `user_class()` once per request in a scoped singleton; an absent account gives `null` and never throws.
- **Step 4, impersonation.** `Lab404\Impersonate\Services\ImpersonateManager::take()` logs the target in on the guard (`quietLogin($to)`) and stores the impersonator's id in the session. So `auth()->id()` is the **impersonated** user, which is the effective author the resolver returns; the real user is `ImpersonateManager::getImpersonatorId()`, set only while `isImpersonating()` is true (`User::getImpersonator()` wraps it). It is session-based: a queue job or a console run has no impersonator. **Ruling (fourth open point, and Task 5):** the impersonator is read from the manager's session directly, with no request-scoped context set by the impersonation feature, because a context would duplicate the session as a second source of truth that can go stale on a leave. This deviates from the addendum's wording ("a request-scoped context") and not from its behaviour. Cost if wrong: if impersonation later moves off the session, only the resolver method changes.
- **Two resolved points for Task 3.** The version row's user takes the active set's actor when the set has one, else the change's resolved user (so the row and the set agree, and a system actor declared on a set holds inside a signed-in request). A set opened by a model write with no active set carries the resolved actor.

### Task 2: Write the failing tests

**Files:**
- Create: `Modules/Core/tests/Integration/Versioning/VersionActorResolverTest.php`
- Create: `Modules/Core/tests/Integration/Versioning/VersionActorAttributionTest.php`
- Create, if the audit needs it: a model in `Modules/Core/tests/Stubs/` with a `user_id` of another meaning

- [x] **Step 1: Resolver cases.** Explicit actor beats session; session beats system; system when nobody is signed in; `null` without the service account.
- [x] **Step 2: End-to-end cases.** A system actor declared on the set is kept inside a request with a signed-in user. Membership rows follow the same resolver. The set's `actor` and the version rows' user agree.
- [x] **Step 3: Foreign `user_id`.** A model whose `user_id` has another meaning is not attributed to that user, as the audit decided.
- [x] **Step 4: Run them and see them fail.** Run: `php artisan test --compact Modules/Core/tests/Unit/Versioning/VersionActorResolverTest.php Modules/Core/tests/Integration/Versioning/VersionActorAttributionTest.php`. Expected: FAIL.

### Task 3: The resolver

**Files:**
- Create: the resolver class in `Modules/Core/app/Versioning/`
- Modify: `VersionChange`, `HasVersions`, `HasVersionedRelations`, `VersionWriter`, as Task 1 found them

- [x] **Step 1: Create the resolver** with the order of the spec: explicit set actor, signed-in user, system service account, `null`.
- [x] **Step 2: Resolve the system account** from `config('permission.users.system')`, cached for the request. A missing account gives `null` and never throws.
- [x] **Step 3: Wire it** into `VersionChange` and `HasVersionedRelations` in place of the direct read of the model attribute. Split the two jobs of `getUserForeignKeyName()` if the audit asked for it.
- [x] **Step 4: Run the tests of Task 2 and the versioning suites.** Run: `php artisan test --compact Modules/Core/tests/Unit/Versioning Modules/Core/tests/Integration/Versioning`. Expected: PASS.
- [x] **Step 5: Commit** `feat(core): resolve the author of a version from the set, the session or the system`.

### Task 4: Models the audit flagged

- [-] **Step 1: One change per flagged model,** each with its own test, in its own module repository. Skip the task and say so here if the audit flagged none. Skipped: no model needed a change, removing the attribute fixed `Contributor`, `ImportSession` and `MediaDraft` by itself.
- [-] **Step 2: Run the suites of every touched module.** Skipped with Step 1: no module besides Core was touched.
- [-] **Step 3: Commit** in each touched module repository. Skipped with Step 1.

### Task 5: The impersonator in the history entry (addendum 2026-12-14)

**Files:**
- Modify: `Modules/Core/database/migrations/2019_05_31_042933_create_version_sets_table.php`, `Modules/Core/database/migrations/2019_05_31_042934_create_versions_table.php` (create migrations edited in place, pre-stable; a nullable unsigned big integer `impersonator_id` and an index through `MigrateUtils::prefixIndex`, next to `user_id`)
- Modify: `Modules/Core/app/Versioning/Data/VersionSetOptions.php`, `Modules/Core/app/Versioning/ActiveVersionSet.php`, `Modules/Core/app/Models/VersionSet.php`, `Modules/Core/app/Models/Version.php`, the resolver of Task 3, `Modules/Core/app/Services/Crud/CrudService.php` (`history()`), the Filament history list the audit of Task 1 names
- Test: `Modules/Core/tests/Unit/Versioning/ImpersonatorResolutionTest.php`, `Modules/Core/tests/Integration/Versioning/ImpersonatorAttributionTest.php`, `Modules/Core/tests/Feature/Crud/HistoryImpersonatorTest.php`

**Interfaces:**
- Consumes: the resolver of Task 3 and the finding of Task 1 Step 4.
- Produces: `VersionSetOptions::$impersonator` as `public Model|int|null $impersonator = null` and `VersionSetOptions::impersonatorId(): ?int` (included in `semanticallyEquals()`); the resolver method `impersonatorId(): ?int`, which reads the real user only when the session is impersonating and is `null` otherwise; a nullable `impersonator_id` on a version set and on its version rows; a `impersonator_id` key in each entry of the history payload.

- [x] **Step 1: Failing tests:**
  - `it('stores the impersonator next to the effective user on a write under impersonation')`.
  - `it('stores a null impersonator on a write without impersonation')`.
  - `it('keeps the reverting user and impersonator of a revert as its own pair')`.
  - `it('carries both ids in the history payload')`.
  - `it('keeps nested sets in one request on the same pair')` (a set opened inside another inherits both).
- [x] **Step 2: Run them and see them fail.** Run: `php artisan test --compact Modules/Core/tests/Unit/Versioning/ImpersonatorResolutionTest.php Modules/Core/tests/Integration/Versioning/ImpersonatorAttributionTest.php Modules/Core/tests/Feature/Crud/HistoryImpersonatorTest.php`. Expected: FAIL.
- [x] **Step 3: Add the column** to both create migrations and the model casts; version rows take the set's value the way they take its actor (read `ActiveVersionSet` and `VersionWriter` to see where the version row's `user_id` is filled and fill `impersonator_id` in the same place).
- [x] **Step 4: Add `impersonatorId()` to the resolver** and pass it into `VersionSetOptions` wherever Task 3 passes the actor, nested and reverting sets included.
- [x] **Step 5: Expose it** (payload only, no Filament list exists): the `history()` payload gets `impersonator_id` per entry; the Filament history list shows "by X (as Y)" when it is set (the label in the language files, as the siblings are).
- [x] **Step 6: Run the tests of this task, the Versioning suites and `composer test:type-coverage`.** Expected: PASS, 100%. Run `php artisan migrate:fresh` on a scratch SQLite database to prove the create migrations. Pint on the touched files.
- [x] **Step 7: Commit** `feat(core): record the impersonator behind a version`.

### Task 6: Consumer cleanup and documentation

- [-] **Step 1: Shop auction.** Skipped: no Shop auction override of `getVersionUserId()` exists. If the auction configuration model still overrides `getVersionUserId()`, remove the override and keep its test green.
- [x] **Step 2: Documentation.** Update the versioning section of `Modules/Core/docs/rag/MODULE.md` with the resolution order and the impersonator column, and the Core README only if it names the old rule.
- [x] **Step 3: Close the plan.** Add the delivery status with the divergences from this plan and a `**Documented in:**` line naming the Core docs. Tick the steps above.

## Delivery status (2026-12-14): delivered

Tasks 1 to 3, 5 and 6 are done; Task 4 and Task 6 Step 1 are `- [-]`: the audit found no model that needed a change and no Shop auction override exists. The code is in `laracore` (branch `feat/version-actor-resolution`); the decisions come from the execution ledger.

**Documented in:** `Modules/Core/docs/rag/VERSIONING_DEVELOPER.md` (section Who a version is attributed to; the history payload), `Modules/Core/docs/rag/MODULE.md` (versioning paragraph).

**Divergences from the plan.**
- The impersonator is not a `VersionSetOptions` field and not in `semanticallyEquals()`: `ActiveVersionSet::versionSet()` derives it as `impersonatorFor(actorId)`, only when the set's actor is the user the session acts as. It is read from `ImpersonateManager` (session), so queue and console runs have none, and an impersonator equal to the actor is not recorded (another guard acting as the impersonator).
- No index on `impersonator_id`: nothing filters by it in v1.
- `impersonator_id` is visible to every holder of `history`, like `user_id`: whoever may know who acted may know who stood behind them (maintainer ruling 2026-12-14).
- No Filament history list exists in Core, CMS, SAO or ERP, so only the history payload exposes it; "by X (as Y)" is for the UI consumers. The payload now carries `user_id` as well, hidden everywhere else, still gated by the `history` permission (an additive API change).
- The system service account stands in only for the console. An anonymous web request has no author; a miss of the lookup is remembered until the seeder calls `forgetSystemAccount()`.
- A set opened without an actor resolves it once and stores it; its rows copy the set's value, so set and rows always agree.
- The model attribute `user_id` no longer takes part, with no opt-in.

**Deferred.** The actor of a revert of another root nested in a set with a different actor stays the session user; UUID user keys are not supported by the resolver; a soft-deleted `system` account is still found.
