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
2. A raw `DB::table` write on a pivot writes no membership row (D42): an accepted, documented limit, pinned so that nobody relies on it silently (Task 2).
3. A content created before this slice has no membership rows: its first revert to a revision before the slice must refuse with the complete-anchor rule (D45, D57), not restore an empty taxonomy (Task 4).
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

**Progress (2026-12-10), branch `feat/cms-versioning-taxonomy` in `Modules/CMS`, commit `a171a5e`, not pushed:**
- Tasks 2 and 3 were done in one commit. Membership rows are written only for a relation the root registers in its descriptor (`RecordsMembershipOnRoot`, `relationRegisteredBy`), so the recording tests needed the descriptors. Test files: `ContentMembershipRecordingTest`, `ContentVersionedRelationsTest`.
- The four relations are declared `RelationCoverage::Complete`: the attach, detach and sync paths are covered by the new tests (D57). Without `Complete`, a complete revert would refuse.
- Task 4, cases "tags and categories restored": done (`ContentTaxonomyRevertTest`, 2 tests green).
- Task 4, case "legacy content refused": **partly covered, one case open.** A revision written under an earlier schema epoch is refused with `EPOCH_CHANGED` (test in `ContentTaxonomyRevertTest`, commit `8a5ef1b`). The epoch fingerprint includes the descriptors (`versionedRelationDescriptors()`), so a content linked before the four relations were declared sits in an earlier epoch and is refused by this path.
- Open: a link written with a raw query inside the same epoch has no membership row, and no history can show it. The probe (raw insert, field change, detach, revert) reports success, restores nothing and writes no revision. This is the raw-write limit of D42. Core is not changed: the history cannot detect it. Decision taken: the limit is documented, not guarded. The CMS README gets a Versioning section (commit `e99b48b` in `Modules/CMS`) that names the limit and says to use the relation methods for every taxonomy write.
- Task 5 (baselines and epochs): done, commit `f4fc557` in `Modules/CMS`. `ContentTaxonomyBaselineTest`: after versioning is switched off, purged and back on, the first save writes a baseline with the taxonomy links; after a schema epoch change, the first save does the same. Both pass without changes to Core. The plan's assertion that the check inserts no epoch row is not tested here: the save of a new epoch inserts that epoch's row by design; the no-insert rule belongs to the revert check (`existingCurrentFor`), which the revert test covers.
- Task 6 (documentation, closing): the README section is done (`e99b48b`); the plan's closing steps (ticks, delivery status, `Documented in`, INDEX line, release question) are not done.

### Task 2: The four pivots record membership

**Files:**
- Modify: `Modules/CMS/app/Models/Pivot/Categorizable.php`, `Locatable.php`, `Contributable.php`, `Taggable.php`
- Test: `Modules/CMS/tests/Integration/Versioning/ContentMembershipRecordingTest.php`

**Interfaces:**
- Consumes: `Modules\Core\Models\Concerns\RecordsMembershipOnRoot` (applied in each pivot class, alongside the existing `TouchesOwnerOnChange` where present).
- Produces: a `created` row per link and a `deleted` row per unlink, with `relation_path` = relation name and `subject_key` = linked id, in the content's active set.

- [ ] **Step 1: Write the failing tests.** Cases: `attach`, `detach`, `sync` of categories, locations and contributors each write the expected rows; tags attached through the morph relation write rows keyed by the tag id; a raw `DB::table()->insert()` into the pivot writes no row (pinned as the documented limit).
- [ ] **Step 2: Run them and see them fail.** `vendor/bin/pest Modules/CMS/tests/Integration/Versioning/ContentMembershipRecordingTest.php`. Expected: FAIL, no membership rows.
- [ ] **Step 3:** Apply `RecordsMembershipOnRoot` to the four pivots. For `Taggable`, the morph type is part of the membership row's identity: the trait's `subject_key` is the tag id only if the morph relation is a single class; if Task 1 showed mixed morph types, stop and record the divergence in **Findings**.
- [ ] **Step 4:** Run the file again. Expected: PASS.
- [ ] **Step 5:** Run `vendor/bin/pest Modules/Core/tests/Integration/Versioning` to confirm no Core regression.
- [ ] **Step 6:** Commit in `Modules/CMS`: `feat(cms): record the taxonomy links of a content in its history (D41, D42)`.

### Task 3: Declare the four relations on Content

**Files:**
- Modify: `Modules/CMS/app/Models/Content.php` (add `versionedRelations()` returning four `RelationDescriptor`s with `ownership` = reference, no authoritative pivot columns)
- Test: `Modules/CMS/tests/Integration/Versioning/ContentVersionedRelationsTest.php`

**Interfaces:**
- Consumes: `Modules\Core\Models\Concerns\HasVersionedRelations` (the trait's `versionedRelations()` contract, `RelationDescriptor` from `Modules\Core\Versioning\Data`).
- Produces: `Content::versionedRelations()` returning the four descriptors in the order categories, tags, locations, contributors.

- [ ] **Step 1: Write the failing tests.** Cases: the descriptor list has the four names, each `reference`, none with pivot columns; `related` is absent from the list; a descriptor set that registers `related` throws the D24 `InvalidArgumentException` (use an anonymous stub subclass of `Content` in the test's own `Stubs` folder, never a class declared in the test file, per `AGENTS.md`); deleting a content detaches its tags without writing membership rows into the delete set (D44, Review Focus 4).
- [ ] **Step 2: Run them and see them fail.**
- [ ] **Step 3:** Add `versionedRelations()` to `Content` with the four descriptors. The `HasVersionedRelations` trait is already present through the base model (Task 1, Step 1); if it is not, add it.
- [ ] **Step 4:** Run the file. Expected: PASS.
- [ ] **Step 5:** Commit in `Modules/CMS`: `feat(cms): declare the taxonomy relations of a content as versioned (D31)`.

### Task 4: A complete revert restores the taxonomy

**Files:**
- Test: `Modules/CMS/tests/Integration/Versioning/ContentTaxonomyRevertTest.php`
- Modify (only if a gap is found in Task 1): none expected.

- [ ] **Step 1: Write the failing tests.** Cases:
  - a content with tags A and B, then `sync` to C: `revertToRevision()` to the first revision gives back A and B, and removes C; the revert is refused when the target is not complete (no anchor), with `RevertRefusedException` reasons from the existing enum, not a silent empty taxonomy;
  - a content created before this slice (no membership rows): the revert to a revision before the slice is refused for the four relations (D45), and the translation part is still refused the same way.
- [ ] **Step 2: Run them and see them fail.**
- [ ] **Step 3:** Make them pass without changing Core. If a Core gap appears, stop, record it in **Findings**, and ask the user before changing Core.
- [ ] **Step 4:** Run the file. Expected: PASS.
- [ ] **Step 5:** Commit in `Modules/CMS`: `test(cms): a complete revert restores the taxonomy of a content (D45, D57)`.

### Task 5: Baselines and epochs cover the taxonomy

**Files:**
- Test: `Modules/CMS/tests/Integration/Versioning/ContentTaxonomyBaselineTest.php`

- [ ] **Step 1: Write the failing tests.** Cases: switching versioning off and on for `cms_contents` (D22) and then saving the content writes a baseline set that includes the membership rows of the four relations (D45); an epoch change of the content's shape (a test-only column added through `Schema::table`, flush the `VersionEpochs` cache as in slice 6) writes a baseline with the membership too, and does not insert an epoch row from the check (D57).
- [ ] **Step 2: Run them and see them fail.**
- [ ] **Step 3:** Make them pass. Expected changes: none in CMS if the Core paths already cover it; otherwise record the gap in **Findings**.
- [ ] **Step 4:** Run the file. Expected: PASS.
- [ ] **Step 5:** Commit in `Modules/CMS` if any code changed: `test(cms): the taxonomy is part of a content baseline (D22, D45)`.

### Task 6: Documentation and close

**Files:**
- Modify: `Modules/CMS/README.md` (a short "Versioning" section: which relations are versioned, that `related()` is not, the revert contract for taxonomy)
- Modify: `docs/superpowers/plans/INDEX.md` (one line naming this plan)
- Modify: `docs/superpowers/plans/2026-10-20-core-versioning-rebuild.md` (the Slice 10 tracking item links to this plan; tick the item only when every task below is done)

- [ ] **Step 1:** Write the README section in English, following the existing README tables and the `docs/` pointers already in the file.
- [ ] **Step 2:** Add the INDEX line: file name and what it covers, no status (`.ai/rules/plans.md`).
- [ ] **Step 3:** Link the parent Slice 10 item to this plan.
- [ ] **Step 4:** Run `vendor/bin/pint --dirty --format agent` in `laraplate/` and in `Modules/CMS`, then the three test files of Tasks 2 to 5 together. Expected: all PASS.
- [ ] **Step 5:** Run the type-coverage gate on the touched CMS files: expected 100%.
- [ ] **Step 6:** Tick the boxes of the finished tasks, add `status: completed` and a `## Delivery status (2026-12-10 or the closing date)` section, add the `**Documented in:**` line naming `Modules/CMS/README.md`, then ask the user whether to cut a release (versioning rules: `scripts/version.sh cms --dry-run`), without bumping anything.

## Open questions for the user before Task 1

1. Confirm the scope is the four D31 relations and nothing else, with `related()` out.
2. The history UI lives in `laraplate-ui`: confirm it is a separate work item, not part of this slice.
3. If Task 1 finds a Core gap (for example on the morph relation of tags), should it be fixed in Core in this slice, or recorded and deferred?
