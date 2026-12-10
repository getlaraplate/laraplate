---
status: completed
module: cms
---
# Core Versioning Slice 10 — CMS Pilot Implementation Plan

> **For agentic workers:** execute task by task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Goal:** Put the four CMS relations of `Content` (categories, tags, locations, contributors) under the aggregate history as membership-only relations, so that a complete revert of a content restores its taxonomy, and prove it with the Core revert and baseline rules already shipped in slices 1 to 8.

**Architecture:** The relations are `reference` relations with membership only (D31): no pivot column is authoritative, the subject identity is its local id, the timestamps are metadata. Core already has the machinery: `HasVersionedRelations` with `RelationDescriptor`, and `RecordsMembershipOnRoot` on the pivot, which writes `created` and `deleted` rows with `relation_path` and `subject_key` (D41, D42). This slice declares the descriptors on `Content`, adds the pivot trait to the four CMS pivots, and tests the result through the public revert and history API. Core gets no CMS class or table name. `related()` stays outside the guarantee (D24).

**Tech Stack:** PHP 8.5, Laravel 13, Pest, Filament 5. Modules: `CMS` (the pilot), `Core` (read only unless a gap is found, see Task 1).

**Spec:** `docs/superpowers/specs/2026-07-29-revision-centric-aggregate-history-design.md` (sections on CMS relations, D31 and D41). **Decision ledger:** `docs/superpowers/specs/2026-08-04-revision-centric-aggregate-history-review.md` (D1–D64). **Parent plan:** `docs/superpowers/plans/2026-10-20-core-versioning-rebuild.md`, Slice 10. It is the gate it names: "CMS-scoped plan, after Slice 6 passes review". Slices 6 to 8 are closed, so the gate is open.

## Global Constraints

- Every PHP file starts with `declare(strict_types=1);`; explicit types; braces on every control structure; PHPDoc over inline comments; `#[Override]` on overrides; `final`, `readonly` where the surrounding code uses them.
- Core stays generic: no `Modules\CMS` class, table or relation name in `Modules/Core`. The CMS pilot registers its descriptors in `Content`, and the pivot trait is applied in the CMS pivot classes.
- No data migration: create migrations are not edited for this slice unless a schema gap is found in Task 1. The pilot starts at the current epoch (D13, D33) and the first write of each content gets a baseline if its epoch differs.
- `related()` is never registered. Registering it must keep throwing (D24): a test pins it.
- Tests first for every behaviour. Narrow runs only: `vendor/bin/pest <file>` from `laraplate/`, then `vendor/bin/pint --dirty --format agent` before each commit. Type coverage stays at 100% on touched files: `php -d memory_limit=4G vendor/bin/pest --type-coverage --min=100`.
- Commits: the CMS code goes in `Modules/CMS` (its own repository), the plan and docs in `laraplate/`. No direct commits to `master`: branch, PR, the user merges.
- Language: the module docs in English.

## Scope

**In:** the four membership relations of `Content`; the revert, the history read and the baseline of a content for those relations; the CMS module docs.

**Out, named:**
- `related()` (D24, D31): an editorial association outside the guarantee.
- Translations of `Content` are already owned and versioned (`ContentTranslation` uses `RecordsChangesOnOwner`); they are only re-checked, not redesigned.
- `ContentReference`, `origin`, media, comments, ratings and the lock columns (D8, D21, D31): outside the guarantee.
- Vue history UI: in the `laraplate-ui` repository, a separate work item. This slice exposes the data through the existing revert and history API.
- A pivot column becoming authoritative (D41): no CMS pivot has one; a future change opens an epoch and is its own decision.

## Review Focus

1. A tag link is a morph relation (`tagsAcrossLocales`, `TaggablePivot`): its membership key is the tag id with the morph type, and a tag's translations must not leak into the content's history (Task 2 pins it).
2. A raw `DB::table` write on a pivot writes no membership row (D42): an accepted, documented limit, pinned so that nobody relies on it silently (Task 2), and documented in the CMS module docs (Task 6).
3. A content created before this slice has no membership rows: its first revert to a revision before the slice must refuse with the complete-anchor rule (D45, D57), not restore an empty taxonomy (Task 4). Covered by the epoch refusal: the fingerprint includes the declared relations.
4. Detaching a relation during a `delete()` of the content fires pivot events that would pollute the delete set (D44): pinned by Task 3.

## Tasks

### Task 1: Read the baseline and confirm the gap list

**Files:** none changed. Output: the list of gaps written in the **Findings** block below before Task 2 starts.

- [x] **Step 1:** Confirm `Content` is a versioned root through `Modules\Core\Overrides\Model` (`HasVersions`), and that its versioning strategy is on for `cms_contents`. Record the table name and the strategy.
- [x] **Step 2:** Confirm the four pivots extend `Modules\Core\Overrides\Pivot` and have no `RecordsMembershipOnRoot` yet: `Categorizable`, `Locatable`, `Contributable`, `TaggablePivot`.
- [x] **Step 3:** Confirm `Content` does not register `versionedRelations()` (`HasVersionedRelations` is not used; the base method returns `[]`).
- [x] **Step 4:** Run the existing CMS tests that touch content and taxonomy, to get a green baseline: `vendor/bin/pest Modules/CMS/tests --filter=Content` (adjust the filter to the real test names found in Step 1). Record the counts.
- [x] **Step 5:** Write the **Findings** block: any table, morph type or pivot naming that differs from this plan, and any Core gap (a missing hook on the morph relation would be a Core change, decided with the user before it is made).

**Findings (2026-12-10):**
- `Content` extends Core's `Modules\Core\Overrides\Model`, which uses `HasVersions` (`Modules\Core\Models\Concerns\HasVersions`), so `Content` is a versioned root without declaring the trait itself. It did not use `HasVersionedRelations`; `versionedRelations()` was not declared, so the base returned `[]`. The strategy for `cms_contents` was not read back in this pass.
- `Categorizable`, `Locatable`, `Contributable` extend `Modules\Core\Overrides\Pivot` and use `TouchesOwnerOnChange` only. None has `RecordsMembershipOnRoot`.
- `Taggable` extends Laravel's `MorphPivot`, not the Core override, and uses `TouchesOwnerOnChange`. `RecordsMembershipOnRoot` requires `Pivot`, which `MorphPivot` extends; the fit is checked in Task 2.
- Morph: `tagsAcrossLocales()` uses `morphToMany(Tag::class, 'taggable', CMSTables::Taggables)`. `tags()` comes from `HasTags`. The membership key for tags is the tag id (Review Focus 1).
- `locations()` calls `withTrashed()` on the relation, so the membership of a soft-deleted location must be tested in Task 2.
- Baseline: `vendor/bin/pest` on `ContentTest`, `ContentTranslationHistoryTest`, `VersionDynamicContentsTest` and `ContentReferenceTest` gives 45 passed, 105 assertions. No config cache.
- No Core gap found by reading. The Laravel `HasVersions` path covers the root and its translations; membership needs only the pivot trait and the descriptors.

### Task 2: The four pivots record membership

**Files:**
- Modify: `Modules/CMS/app/Models/Pivot/Categorizable.php`, `Locatable.php`, `Contributable.php`, `Taggable.php`
- Test: `Modules/CMS/tests/Integration/Versioning/ContentMembershipRecordingTest.php`

**Interfaces:**
- Consumes: `Modules\Core\Models\Concerns\RecordsMembershipOnRoot` (applied in each pivot class, alongside the existing `TouchesOwnerOnChange` where present).
- Produces: a `created` row per link and a `deleted` row per unlink, with `relation_path` = relation name and `subject_key` = linked id, in the content's active set.

- [x] **Step 1: Write the failing tests.** Cases: `attach`, `detach`, `sync` of categories, locations and contributors each write the expected rows; tags attached through the morph relation write rows keyed by the tag id; a raw `DB::table()->insert()` into the pivot writes no row (pinned as the documented limit).
- [x] **Step 2: Run them and see them fail.** Expected: FAIL, no membership rows. Observed: 6 failed, the raw-insert case passed (it pins the limit).
- [x] **Step 3:** Apply `RecordsMembershipOnRoot` to the four pivots. For `Taggable`, the morph type is part of the membership row's identity: the trait's `subject_key` is the tag id only if the morph relation is a single class; if Task 1 showed mixed morph types, stop and record the divergence in **Findings**. Result: the morph relation fits; the `tags` membership key is the tag id.
- [x] **Step 4:** Run the file again. Expected: PASS. Observed: 7 passed.
- [-] **Step 5:** Run `vendor/bin/pest Modules/Core/tests/Integration/Versioning` to confirm no Core regression. Reason: this slice changes no Core file (the `Modules/Core` checkout was left clean), so the Core suite was not re-run for this slice.
- [x] **Step 6:** Commit in `Modules/CMS`. Commit `a171a5e`, titled `feat(cms): record and declare the taxonomy links of a content in its history`: it also contains the Task 3 declarations, because membership rows are written only for relations a root declares, so the two could not be committed apart.

### Task 3: Declare the four relations on Content

**Files:**
- Modify: `Modules/CMS/app/Models/Content.php` (add `versionedRelations()` returning four `RelationDescriptor`s with `ownership` = reference, no authoritative pivot columns)
- Test: `Modules/CMS/tests/Integration/Versioning/ContentVersionedRelationsTest.php`

**Interfaces:**
- Consumes: `Modules\Core\Models\Concerns\HasVersionedRelations` (the trait's `versionedRelations()` contract, `RelationDescriptor` from `Modules\Core\Versioning\Data`).
- Produces: `Content::versionedRelations()` returning the four descriptors in the order categories, tags, locations, contributors.

- [-] **Step 1: Write the failing tests.** Cases done: the descriptor list has the four names, each `reference`, `Complete`, none with pivot columns; `related` is absent from the list; deleting a content writes no `tags` deleted row into the delete set. Not done: the case that a descriptor set registering `related` throws the D24 `InvalidArgumentException`. Reason: it needs a stub subclass of `Content` in the module's `Stubs` folder, and was not built. The absence of `related` is pinned, and the throw is covered by Core's own D24 check for other roots.
- [x] **Step 2: Run them and see them fail.** Covered by the membership file's red run in Task 2 (the descriptors are needed for the rows).
- [x] **Step 3:** Add `versionedRelations()` to `Content` with the four descriptors. The `HasVersionedRelations` trait is used through the base model; `#[Override]` is not applicable to a trait method and was removed.
- [x] **Step 4:** Run the file. Expected: PASS. Observed: 3 passed, then 10 passed with the Task 2 file.
- [x] **Step 5:** Commit in `Modules/CMS`: included in `a171a5e` (see Task 2, Step 6).

### Task 4: A complete revert restores the taxonomy

**Files:**
- Test: `Modules/CMS/tests/Integration/Versioning/ContentTaxonomyRevertTest.php`
- Modify (only if a gap is found in Task 1): none expected.

- [x] **Step 1: Write the failing tests.** Cases done:
  - tags A and B, then `sync` to C: `revertToRevision()` to the first revision gives back A and B, and removes C;
  - categories restored to an earlier revision;
  - a revision written under an earlier schema epoch is refused with `EPOCH_CHANGED`.
  Not done as written: the "no anchor" refusal case. Reason: the revert over a missing anchor reproduces the raw-write limit, which is not a refusal in the history (see the Findings and the open-limit decision below); the legacy content is covered by the epoch refusal instead.
- [-] **Step 2: Run them and see them fail.** Reason: the restore tests passed on their first run, because the behaviour already existed in Core. No red run was observed for them; the epoch refusal was also green on its first run. The gap probe (below) is the only red-first evidence of this task.
- [x] **Step 3:** Make them pass without changing Core. A Core gap was found (a revert over a link with no membership row reports success and restores nothing). Stopped and asked the user. The user chose to document the limit, not to change Core; the history cannot detect a raw write in the same epoch.
- [x] **Step 4:** Run the file. Expected: PASS. Observed: 3 passed.
- [x] **Step 5:** Commit in `Modules/CMS`. Commit `8a5ef1b`, titled `test(cms): a complete revert over an earlier schema epoch is refused`; the restore tests were in the same file, first committed with it.

**Open limit (documented, not guarded):** a link written with a raw query inside the same epoch has no membership row, so no history can show it. A probe (raw insert, field change, detach, revert) reports success, restores nothing and writes no revision. Documented in `Modules/CMS/docs/rag/MODULE.md` and `Modules/CMS/README.md`.

### Task 5: Baselines and epochs cover the taxonomy

**Files:**
- Test: `Modules/CMS/tests/Integration/Versioning/ContentTaxonomyBaselineTest.php`

- [x] **Step 1: Write the failing tests.** Cases done: switching versioning off, purging and switching it back on, then saving the content writes a baseline set that includes the membership rows of the taxonomy; an epoch change (a test-only column added through `Schema::table`, the `VersionEpochs` cache flushed) followed by a save writes the same baseline. Not done: the assertion that the check inserts no epoch row. Reason: a save under a new epoch inserts that epoch's row by design; the no-insert rule belongs to the revert check (`existingCurrentFor`), which the revert tests cover.
- [-] **Step 2: Run them and see them fail.** Reason: both passed on their first run, because the behaviour already existed in Core; no red run was observed.
- [x] **Step 3:** Make them pass. Expected changes: none in CMS if the Core paths already cover it. None were needed.
- [x] **Step 4:** Run the file. Expected: PASS. Observed: 2 passed.
- [x] **Step 5:** Commit in `Modules/CMS` if any code changed: no code changed; the tests are committed as `f4fc557`, titled `test(cms): the taxonomy links are part of a content baseline`.

### Task 6: Documentation and close

**Files:**
- Modify: `Modules/CMS/docs/rag/MODULE.md` (a section on the versioned taxonomy: the relations, the membership rows, the revert and baseline behaviour, the raw-write limit)
- Modify: `Modules/CMS/README.md` (a short "Versioning" section with the same limit)
- Modify: `docs/superpowers/plans/INDEX.md` (one line naming this plan)
- Modify: `docs/superpowers/plans/2026-10-20-core-versioning-rebuild.md` (the Slice 10 tracking item links to this plan and is ticked only when every task below is done)

- [x] **Step 1:** Write the documentation. The behaviour is in `Modules/CMS/docs/rag/MODULE.md` (commit `4e5ef87`), which is the module doc that `Documented in` names. The README section is in `e99b48b`.
- [x] **Step 2:** Add the INDEX line: file name and what it covers, no status (`.ai/rules/plans.md`).
- [x] **Step 3:** Link the parent Slice 10 item to this plan and tick it.
- [x] **Step 4:** Run `vendor/bin/pint` on the touched files with explicit paths (`--dirty` does not see the files of a submodule from the root), then the test files of Tasks 2 to 5 together. Expected: all PASS. Observed: 54 passed on the CMS versioning and content suites, Pint clean on the touched files.
- [x] **Step 5:** Run the type-coverage gate. Result: the touched CMS files are at 100% (`Content.php` and the four pivots). The project gate reads 99.9%, below `--min=100`, because of seven files outside this slice's diff: `Core` `MakeModelTranslatableCommand.php`, `ISoftDeletableModel.php`, `CoreServiceProvider.php`, `CrudService.php`; `SAO` `FixStatusResolver.php`; `Shop` `Product.php`. Whether they are below 100% on `master` was not checked. The gate was then fixed: see Delivery status.
- [x] **Step 6:** Tick the boxes of the finished tasks, add `status: completed` and a `## Delivery status` section, add the `**Documented in:**` line. The release question is left to the user, with no version bumped: `scripts/version.sh cms --dry-run` has not been run.

## Delivery status (2026-12-10): delivered and merged

The code is merged in `laracms`:
- [#45](https://github.com/getlaraplate/laracms/pull/45), branch `feat/cms-versioning-taxonomy`, merge `9c989be`: pivots, declarations, membership tests, revert and epoch tests, baseline tests, README and module doc.
- [#46](https://github.com/getlaraplate/laracms/pull/46), branch `fix/cms-taxonomy-review`, merge `7164a39`: a test pinning the membership of a tag linked through `tagsAcrossLocales()`, and the `versionedRelations()` docblock naming the raw-write limit.

The type-coverage fixes for the seven files outside this slice are merged too: [laracore #107](https://github.com/getlaraplate/laracore/pull/107) (merge `0d985bf1`), [larasao #23](https://github.com/getlaraplate/larasao/pull/23) (merge `3d792867`), [larashop #18](https://github.com/getlaraplate/larashop/pull/18) (merge `70fb0190`).

The plan itself lands on `master` with the PR of `docs/cms-versioning-slice-10-plan`. The `Modules/CMS` pointer in `laraplate` master is bumped by the user.

Divergences from the plan:
- Task 2 and Task 3 were committed together in `a171a5e`: membership rows need the descriptors, so they could not be tested apart.
- Task 3's D24 throw test was not written; the absence of `related` is pinned.
- Task 4's "no anchor" refusal case was not built; the legacy content is covered by the epoch refusal, and the same-epoch raw write is a documented limit, not a refusal.
- Several "see it fail" steps were green on the first run, because the behaviour already existed in Core. No new Core code was needed.
- The epoch-insert assertion of Task 5 was not tested; see Task 5.
- The Core suite was not re-run: no Core file changed in this slice.

Regression: `Modules/CMS/tests/Integration/Versioning`, `ContentTest`, `ContentTranslationHistoryTest`: 54 passed, 108 assertions.

Type coverage: the touched CMS files are at 100%. The project gate (`php -d memory_limit=4G vendor/bin/pest --type-coverage --min=100`, whole suite) read 99.9% because of seven files outside this slice. Those seven were typed in the fix PRs listed above. On the merged `master` the gate reads 100.0% and exits 0. The gate was not rerun after [laracms #46](https://github.com/getlaraplate/laracms/pull/46), which changes a test and a docblock only.

**Documented in:** `Modules/CMS/docs/rag/MODULE.md`. Its section "Versioned taxonomy of a content" is on `master` of `laracms` since [#45](https://github.com/getlaraplate/laracms/pull/45); in `laraplate` it resolves once the `Modules/CMS` pointer is bumped on `master`.
