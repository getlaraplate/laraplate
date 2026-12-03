---
status: completed
module: core
---
# Core Versioning Rebuild, Slice 8 — Compaction

> **For agentic workers:** execute task by task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

## Delivery status (2026-12-03): delivered

All four parts are done. Commits:
- **Core getlaraplate/laracore#90**, merged on 2026-11-30 and released in Core `v2.6.0`:
  - A1 `447e5c8c`;
  - B1 and B2 `26830b7d`;
  - C1 `8f58e8c0`;
  - D1 and D2 `a6078b72`;
  - documentation `8ec4f2df`;
  - a test expectation corrected, `2b7e89f3`;
  - the fixes of the final review, `98e15cda`.
- **This repository:**
  - getlaraplate/laraplate#105: the plan, D64 in the review log;
  - this closing.

D64, proposed in this plan, was approved with it on 2026-11-30 and built as written.

Divergences from the plan:
- B1 and B2 went in one commit, and so did D1 and D2.
- Steps 2–4 could not run where the code was written: the tests were written first, and ran for the first time in the host app after the merge.
- `AggregateAnchors` also exposes `everyRowFromAnchor()`, `latestBaselineAtOrBefore()`, `epochOf()` and the static `replay()`, which the compactor and the planner share.
- `Versioning\HistoryRoots` was added for both commands: it resolves `--model` to a versioned class and reads the live records from the roots of the history sets, in chunks.
- The test of D1 is the existing `Modules/Core/tests/Feature/Console/CompactVersionsCommandTest.php`, rewritten, not a new `CompactVersionsTest.php`.
- The scenarios shared by the tests live in `Modules/Core/tests/Stubs/Versioning/CompactionStates.php` and `CompactionScenarios.php`.
- `versions:check-anchors` names three reasons: the earliest set is not a baseline, was not captured atomically, or holds no image of the record.

**Final review** by a fresh reviewer: eight findings, fixed in `98e15cda`. An int and a string link key no longer make two streams. The translations and links rebuilt at a revision keep one order after a compaction. `versions:check-anchors` reads the capture. The rows of a long stretch are read in chunks. The legacy `Version::revert()` refuses a row before the cut-off too. A cut-off at the anchor leaves its mark. A second run at the same cut-off changes nothing. `--older-than` given with no value is refused, not read as absent.

A consequence of D59, documented in Core: a plain model written outside an application transaction has `best_effort` sets, so its history compacts only from its first atomic baseline on.

Regression on 2026-12-03, run by the user in the host app: `tests/Integration/Versioning`, `tests/Feature/Console/CompactVersionsCommandTest.php`, `tests/Feature/Console/CheckVersionAnchorsCommandTest.php`, `tests/Feature/Controllers/CrudHistoryTest.php` and `tests/Feature/Crud/RevertRouteTest.php` are green.

**Documented in:** `Modules/Core/docs/rag/MODULE.md`, `Modules/Core/docs/rag/VERSIONING_DEVELOPER.md`, `Modules/Core/docs/CRUD_SYSTEM.md`.

**Goal:** `versions:compact` shortens the history of live records at a cut-off revision R, by a merged diff (default) or a snapshot rewrite (option), refuses what it cannot do safely, and leaves no revision before R as a revert target; `versions:check-anchors` reports any record whose earliest retained history is no complete anchor.

**Parent plan:** `docs/superpowers/plans/2026-10-20-core-versioning-rebuild.md`, Slice 8. **Spec:** `docs/superpowers/specs/2026-07-29-revision-centric-aggregate-history-design.md` ("Retention", "Compaction (D18)"). **Decisions:** D18, D19, D38 (replaced), D45, D46, D47, D53, D58, D59 in `docs/superpowers/specs/2026-08-04-revision-centric-aggregate-history-review.md`.

**Proposed in this plan, to confirm at review (recorded as D64 in Task A1):**

- **The anchor of a compaction is the root's complete anchor**, the latest `atomic` set of kind `baseline` at or before R in R's epoch (D45, D47, D53): the same anchor the revert replays links and translations from (Slice 6). It is kept whole; every set before it is deleted.
- **The snapshot-rewrite variant makes set R the root's new anchor.** It replaces the rows of set R with the image of the aggregate as of R and stores the set as `baseline` (`baseline_from_sequence` null: the whole set is the image), then deletes every set before R. This is the second change a set undergoes after it is written, after D58's null link, and only a compaction makes it.
- **The cut-off is chosen per record by the command:** `--older-than=<days>` (R is the latest set of the record older than that) or `--keep=<n>` (R leaves the newest n sets of the record after it); one of the two is required. `--model=<class or alias>` and `--id=<key>` narrow it, `--snapshot` picks the variant, `--dry-run` reports what would change and writes nothing. Manual, not scheduled, nothing seeded.
- **The history route tells the client where the compaction cut**, `data.compacted_before` (the cut-off revision, or null), so the sets before it are shown as one compacted entry (D46).

**Architecture:** four parts, each closed (tests, regression, commit) before the next.

- **Part A — Anchors and the preflight.** The anchor lookup of `RevisionReverter` moves to a shared `Versioning\AggregateAnchors`; a `CompactionPlanner` decides, per record and cut-off, whether a compaction may run (anchor, atomic stretch, one epoch) and what it would touch.
- **Part B — The merged diff (default) and its consequences.** Each stream (the root's columns, each locale, each link) gets one merged row in place at its last row up to R; the empty sets of the stretch and every set before the anchor go. A revert before the cut-off is refused (D46); the history route reports the cut-off.
- **Part C — The snapshot rewrite (option).**
- **Part D — The commands.** `versions:compact` replaces the D38 stub; `versions:check-anchors`.

**Tech Stack:** PHP 8.5, Laravel 13, Pest. Module: `Core`.

## Global Constraints

- As in the parent plan: `declare(strict_types=1);`, explicit types, PHPDoc over inline comments, `#[Override]` only on real overrides (never on a method that redefines a trait method), tests first, Pint from the root on an explicit file list, commits inside the module repository with `/usr/bin/git`, no `Co-Authored-By` trailer, a branch and a PR per repository. Run the Core Integration folder per subfolder.
- Type coverage stays at 100%; PHPStan reports of the touched files are compared before and after; nothing is silenced.
- No schema change: `compacted_at` already exists on `core_versions` (D19).
- Rewriting a version row is sanctioned only here, and marks it with `compacted_at` (D18, D19).
- Facts this plan relies on (read on 2026-11-30):
  - `RevisionReverter::anchorSet()` (private) finds the latest `baseline` set captured `atomic` at or before a revision, in the revision's epoch; `rowsFromAnchor()` replays a stream from the anchor's image (rows from `baseline_from_sequence` in a baseline set, the whole set when it is null); `translationsAsOf()` is public, the links and columns readers are private.
  - Root rows hold the changed columns (`DIFF`) or the whole image (`SNAPSHOT`) in `contents`, the previous values in `original_contents`; a locale row has `relation_path = translations` and `subject_key = {locale}`, its first row is a complete `SNAPSHOT` (D45 rule 3); a link row has the relation as `relation_path`, `subject_key = {id}`, `change_type` `created`/`updated`/`deleted`, the declared pivot columns in `contents`.
  - `core_versions.version_set_id` cascades on delete; `reverted_from_set_id` is set to null when its target set goes (D58); snapshot sets of records deleted for good have a root `deleted` row and are never compacted (they belong to Slice 7).
  - `CompactVersions` (`versions:compact {modelClass?} {id?}`) refuses and writes nothing (D38).

## Review Focus

- **A record compacted twice.** The second run at a later R finds the merged rows of the first as ordinary rows of the stretch and merges them again; reconstruction at every retained revision stays identical.
- **A locale or a link created and removed inside the stretch.** It leaves no row at all; one present in the anchor and removed in the stretch keeps a `deleted` row.
- **A revert set inside the stretch.** It is merged like any change; a revert set pointing at a set the compaction deletes keeps a null link (D58), and stays.
- **A record with nothing before R but its anchor.** Nothing to do, reported as such, nothing written.
- **Records deleted for good.** Their snapshot sets are never touched by a compaction.

---

## Part A — Anchors and the preflight

### Task A1: `AggregateAnchors` and `CompactionPlanner`

**Files:**
- Create: `Modules/Core/app/Versioning/AggregateAnchors.php`, `Modules/Core/app/Versioning/CompactionPlanner.php`, `Modules/Core/app/Versioning/Data/CompactionPlan.php`, `Modules/Core/app/Versioning/Exceptions/CompactionRefusedException.php`
- Modify: `Modules/Core/app/Versioning/RevisionReverter.php` (uses `AggregateAnchors` instead of its private `anchorSet()`, `setsOf()`, `rowsFromAnchor()`; behaviour unchanged)
- Test: `Modules/Core/tests/Integration/Versioning/CompactionPlannerTest.php`
- Docs: the review log gets D64 (above)

**Interfaces:**
- Produces: `AggregateAnchors::anchorAtOrBefore(Model $root, int $revision): ?VersionSet`, `AggregateAnchors::setsOf(Model $root): Builder<VersionSet>`, `AggregateAnchors::rowsFromAnchor(Model $root, ?string $relationPath, int $revision, VersionSet $anchor): Collection<int, Version>` (a null path is the root's own rows).
- Produces: `CompactionPlanner::plan(Model $root, int $cutoff): CompactionPlan`; `CompactionPlan(int $cutoff, int $anchor, list<int> $setsBeforeAnchor, list<int> $stretch)` with `isEmpty()` (nothing between the anchor and R, nothing before the anchor).
- Produces: `CompactionRefusedException(string $reason, list<int> $sets = [])`, reasons `NO_ANCHOR` (`no-anchor`), `NOT_ATOMIC` (`not-atomic`, D59, the sets named), `EPOCH_CHANGED` (`epoch-changed`, a row of the stretch in another epoch than the anchor's), `NOT_A_REVISION_OF_THIS_RECORD`, `DELETED_RECORD` (a snapshot set of a record deleted for good).

- [x] **Step 1: Failing tests:** a record with a baseline, then three changes, planned at the third, gives the baseline as anchor, the sets before it, and the stretch; a stretch holding a `best_effort` set is refused `not-atomic` naming it (D59); a stretch holding a row of another epoch is refused `epoch-changed`; a revision with no complete anchor is refused `no-anchor`; a cut-off equal to the anchor gives an empty plan; the revert tests of Slice 6 still pass on `AggregateAnchors`.
- [x] **Step 2–4:** run and fail, implement, run (`tests/Integration/Versioning` per file).
- [x] **Step 5:** Record D64 in the review log. Commit (`refactor(versioning): the aggregate anchors, shared; the compaction planner (D59)`).

### Part A closing

- [x] Regression of the Versioning folder (the revert must not move).

---

## Part B — The merged diff and its consequences

### Task B1: `HistoryCompactor::compact()`, merged diff

**Files:**
- Create: `Modules/Core/app/Versioning/HistoryCompactor.php`, `Modules/Core/app/Versioning/Data/CompactionReport.php`
- Test: `Modules/Core/tests/Integration/Versioning/CompactionMergedDiffTest.php`

**Interfaces:**
- Consumes: `CompactionPlanner::plan()`, `AggregateAnchors::rowsFromAnchor()` from A1.
- Produces: `HistoryCompactor::compact(Model $root, int $cutoff, bool $snapshot = false): CompactionReport`; `CompactionReport(int $cutoff, int $setsRemoved, int $rowsRemoved, int $rowsRewritten)`.

- [x] **Step 1: Failing tests (D18):**
  - the root `S0 d1 d2 d3 d4 d5` (one row per set) compacted at d3 keeps `S0`, one `DIFF` row at d3's coordinate holding every column changed in d1 to d3 with the latest values in `contents` and the earliest in `original_contents`, marked `compacted_at`, then d4 and d5 unchanged; the sets of d1 and d2 are gone;
  - the state rebuilt at every retained revision at or after R (columns by `stateAsOf()`, locales by `translationsAsOf()`, links by the link replay) is identical before and after;
  - a locale changed in the stretch gets one merged row; one created in the stretch gets one `created` `SNAPSHOT` row with its full image; one created and removed in the stretch leaves no row; one present in the anchor and removed in the stretch keeps one `deleted` row;
  - links: the same four cases, by `subject_key`;
  - every set before the anchor is removed with its rows, and a revert set pointing at one keeps a null `reverted_from_set_id` (D58);
  - a second compaction at a later R keeps the states identical;
  - the whole compaction is one transaction with the root locked; a refusal from the planner writes nothing.
- [x] **Step 2–4:** run and fail, implement, run. The merge per stream: the earliest `original_contents` and the latest `contents` per column for `DIFF` rows; a `SNAPSHOT` row in the stretch restarts the merge from its image; the merged row is the stream's last row up to R, rewritten in place, the stream's other rows of the stretch deleted; then every set of the stretch left with no row and every set before the anchor are deleted.
- [x] **Step 5:** Commit (`feat(versioning): compact the history by a merged diff at a cut-off (D18)`). Committed with B2 as one commit.

### Task B2: No revert before the cut-off; the history says where it is (D46)

**Files:**
- Modify: `Modules/Core/app/Versioning/RevisionReverter.php` (refuses a revision below the root's cut-off: `RevertRefusedException::COMPACTED`, `compacted`, "The history before this revision was compacted."), `Modules/Core/app/Versioning/AggregateAnchors.php` (`compactedBefore(Model $root): ?int`, the highest `version_set_id` among the root's rows with `compacted_at`), `Modules/Core/app/Services/Crud/CrudService.php` (`history()` adds `compacted_before`)
- Test: `Modules/Core/tests/Integration/Versioning/CompactionRevertTest.php`, `Modules/Core/tests/Feature/Controllers/CrudHistoryTest.php`

- [x] **Step 1: Failing tests (D46):** the example of D46 (root `S0@1 d@2 d@3 d@4`, locale `en` `SNAP@1 d@2 SNAP@3 d@4`, compacted at 4): reverts to sets 1 and 3 are refused `compacted`, a revert to 4 and later rebuilds the state as it was; `currentRevision()` is unchanged by a compaction; the history route of a compacted record answers `data.compacted_before` equal to the cut-off, null for one never compacted.
- [x] **Step 2–4:** run and fail, implement, run.
- [x] **Step 5:** Commit (`feat(versioning): no revert before a compaction's cut-off (D46)`). Committed with B1 as one commit.

### Part B closing

- [x] Regression per suite; `MODULE.md` and `VERSIONING_DEVELOPER.md` of Core (compaction, what it keeps, what it refuses, the cut-off for reverts and the history route); `CRUD_SYSTEM.md` (`compacted_before`).

---

## Part C — The snapshot rewrite

### Task C1: `--snapshot`

**Files:**
- Modify: `Modules/Core/app/Versioning/HistoryCompactor.php`
- Test: `Modules/Core/tests/Integration/Versioning/CompactionSnapshotTest.php`

**Interfaces:**
- Consumes: the readers of the state as of a revision (`Version::stateAsOf()`, `RevisionReverter::translationsAsOf()`, the link replay, exposed by A1 as `AggregateAnchors::linksAsOf(Model $root, int $revision, VersionSet $anchor): array<string, array<int|string, array<string, mixed>>>`).

- [x] **Step 1: Failing tests (D18, D64):** compacted with `snapshot: true` at R, the record keeps set R and the sets after it only; set R holds a root `SNAPSHOT` row of the columns as of R, one `SNAPSHOT` row per locale and one `created` row per link, all marked `compacted_at`, with set R's own coordinates kept for its first row, and is stored as `baseline`; the state rebuilt at R and after is identical before and after; the original values before R are gone (no `original_contents` survives before R); a later revert to R is allowed, one before R refused.
- [x] **Step 2–4:** run and fail, implement, run.
- [x] **Step 5:** Commit (`feat(versioning): compact the history by a snapshot rewrite (D18)`).

### Part C closing

- [x] Regression of the Versioning folder; `MODULE.md` of Core (the option, and that set R becomes the anchor).

---

## Part D — The commands

### Task D1: `versions:compact`

**Files:**
- Modify: `Modules/Core/app/Console/CompactVersions.php` (replaces the D38 body: `versions:compact {--older-than=} {--keep=} {--model=} {--id=} {--snapshot} {--dry-run}`)
- Test: `Modules/Core/tests/Feature/Console/CompactVersionsTest.php` (the D38 test is replaced: its premise, "refuses", no longer holds)

- [x] **Step 1: Failing tests:** without `--older-than` or `--keep` it fails and writes nothing; `--keep=2` on a record with five sets compacts at the third newest; `--older-than=30` compacts at the latest set older than 30 days; `--model` and `--id` narrow it; `--dry-run` prints the records and counts and writes nothing; a refused record is reported with its reason and the others are compacted; records deleted for good are never touched; the summary lists records compacted, refused and left as they were.
- [x] **Step 2–4:** run and fail, implement (records found from `core_versions_sets` by root, in chunks), run.
- [x] **Step 5:** Commit (`feat(versioning): versions:compact at a cut-off (D18)`). Committed with D2 as one commit.

### Task D2: `versions:check-anchors`

**Files:**
- Create: `Modules/Core/app/Console/CheckVersionAnchorsCommand.php` (`versions:check-anchors {--model=}`)
- Test: `Modules/Core/tests/Feature/Console/CheckVersionAnchorsCommandTest.php`

- [x] **Step 1: Failing tests (D18 verification):** a record whose earliest retained set is no `atomic` baseline is listed with its class and key; a healthy record is not; snapshot sets of records deleted for good are ignored; the command exits with failure when it lists any.
- [x] **Step 2–4:** run and fail, implement, run.
- [x] **Step 5:** Commit (`feat(versioning): versions:check-anchors`). Committed with D1 as one commit.

### Part D closing and slice closing

- [x] **Documentation:** `MODULE.md` and the command catalog of Core (`versions:compact`, `versions:check-anchors`; D38's note on the stub removed); the spec and review status lines; the parent plan (tick Slice 8; Slice 9 reads the compacted entries).
- [x] **Regression** per suite, recorded in the delivery status.
- [x] **Commit** in Core and `laraplate/`; PRs.

