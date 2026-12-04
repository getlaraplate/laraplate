---
status: completed
module: sao
---
# SAO Ticket Timeline After a Compaction, Slice 9 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [x]`) syntax for tracking.

**Goal:** After a Core compaction, the SAO ticket timeline shows the revisions before the cut-off as one `compacted` entry, not as separate changes, and keeps the opening and every later revision as they are.

**Architecture:** `TicketTimelineService` already merges comments and Core versions (`6970f60`). It gains one rule: every version row of the ticket that is before the cut-off or marked `compacted_at`, except the opening, collapses into one `TimelineEntry` of kind `compacted`. The cut-off is read from Core's `AggregateAnchors::compactedBefore()`; SAO does not query `compacted_at` for it. The Filament timeline view renders the new kind.

**Tech Stack:** PHP 8.5, Laravel 13, Filament 5, Pest. Modules: `SAO` (reads `Core`).

**Spec:** `docs/superpowers/specs/2026-08-04-revision-centric-aggregate-history-review.md`, decisions D18, D27 and D46 (the compacted entry and the timeline read the sets before the cut-off the same way); `docs/superpowers/specs/2026-07-31-sao-module-design.md` (the timeline as a read model over Core's versions and comments, no activity table). Parent: `docs/superpowers/plans/2026-10-20-core-versioning-rebuild.md`, Slice 9.

## Global Constraints

- The timeline stays a read model: no table, no write, no new Core API. It reads `Version` rows and `AggregateAnchors::compactedBefore()` only.
- Read-only in the backoffice: nothing in this slice adds an action.
- Lang keys are added to all four SAO locales present: `it`, `en`, `de`, `es`, `sl` (five files, one each).
- Code and comments in English; chat in Italian.
- No `Co-Authored-By` trailer in commits. Commits on a branch in a worktree, PR into `master`; no direct commit to `master`.

## Review Focus

- **A ticket compacted twice.** The second cut-off is later; the first compacted entry's rows are now at or before the new cut-off and collapse into the new entry only once.
- **Opening kept.** A `created` row is never folded, even when it sits before the cut-off; a ticket whose compaction left only its opening shows the opening alone, with no compacted entry.
- **Nothing compacted.** A ticket with no `compacted_at` row and a `compactedBefore()` of null renders exactly as today (existing tests unchanged).
- **Snapshot-rewrite variant.** After `--snapshot` the earlier rows are gone; the compacted entry still appears once, from the set that became the anchor.
- **Comments interleaved.** A comment posted before the cut-off stays a comment and keeps its place; the compacted entry sits at the earliest folded row's time.
- **Changes after the cut-off.** Revisions at or after the cut-off stay individual entries, in order.

---

## Task 1: Fold the compacted revisions in `TicketTimelineService`

**Files:**
- Modify: `Modules/SAO/app/Services/TicketTimelineService.php` (the `changes()` method)
- Modify: `Modules/SAO/app/Data/TimelineEntry.php` (a `compacted()` constructor; kind `compacted`; `changes` holds the union of changed columns, `previous` empty)
- Test: `Modules/SAO/tests/Feature/Services/TicketTimelineCompactionTest.php`

**Interfaces:**
- Consumes: `Modules\Core\Versioning\AggregateAnchors::compactedBefore(Model $root): ?int` (public, from Core v2.6.0); `Modules\Core\Versioning\HistoryCompactor::compact(Model $root, int $cutoff, bool $snapshot = false): CompactionReport` (tests only, to produce a compaction).
- Produces: `TimelineEntry::compacted(CarbonInterface $occurred_at, array<string, mixed> $changes): self`, kind `'compacted'`, `authorId()` null.

- [x] **Step 1: Write the failing tests**
  - a ticket with its opening and five title changes, compacted at the third change set: the timeline is the opening, one `compacted` entry whose `changes()` keys are the columns changed before the cut-off, then the revisions after the cut-off, each a `change` entry, in order;
  - a ticket compacted with `snapshot: true`: the timeline is the opening, one `compacted` entry, then the later changes;
  - a ticket never compacted: the timeline equals the one of the existing tests (kind list unchanged);
  - a comment posted between two compacted revisions keeps kind `comment` and its place in order;
  - a ticket compacted twice: exactly one `compacted` entry.

- [x] **Step 2: Run the tests and see them fail**

Run: `vendor/bin/pest Modules/SAO/tests/Feature/Services/TicketTimelineCompactionTest.php`
Expected: FAIL, the `compacted` kind does not exist.

- [x] **Step 3: Implement**
  - `TicketTimelineService::changes()` partitions the version rows: `Created` rows stay as they are; rows with `compacted_at` set or `version_set_id` below `compactedBefore()` (when not null) fold into one `TimelineEntry::compacted()` placed at the earliest folded row's `created_at`; the rest map as today.
  - The fold is one pass over the rows already loaded: no extra query per row.

- [x] **Step 4: Run the tests and see them pass**

Run: `vendor/bin/pest Modules/SAO/tests/Feature/Services/TicketTimelineServiceTest.php Modules/SAO/tests/Feature/Services/TicketTimelineCompactionTest.php`
Expected: PASS, both files.

- [x] **Step 5: Commit** (`feat(sao): fold the compacted ticket revisions into one timeline entry (D46)`)

---

## Task 2: Render the compacted entry

**Files:**
- Modify: `Modules/SAO/resources/views/filament/tickets/timeline.blade.php` (the grey style for `compacted`, the label from the lang key)
- Modify: `Modules/SAO/lang/{it,en,de,es,sl}/sao.php` (one key `compactedEntry` next to `noHistoryYet`)
- Test: `Modules/SAO/tests/Feature/Filament/TicketResourceTest.php` (the existing Filament test; add a case that renders a compacted ticket's timeline)

**Interfaces:**
- Consumes: the `compacted` kind from Task 1.
- Produces: none.

- [x] **Step 1: Write the failing test:** the Filament ticket view of a compacted ticket contains the translated `compactedEntry` text and does not list the folded revisions one by one.

- [x] **Step 2: Run it and see it fail**

Run: `vendor/bin/pest Modules/SAO/tests/Feature/Filament/TicketResourceTest.php --filter=compacted`
Expected: FAIL.

- [x] **Step 3: Implement** the blade branch and the five lang keys (Italian: "Revisioni precedenti compattate"; English: "Earlier revisions compacted"; German, Spanish and Slovenian translated in the same form).

- [x] **Step 4: Run it and see it pass**

Run: `vendor/bin/pest Modules/SAO/tests/Feature/Filament/TicketResourceTest.php`
Expected: PASS.

- [x] **Step 5: Commit** (`feat(sao): show the compacted timeline entry in the ticket view`)

---

## Task 3: Documentation and closing

**Files:**
- Modify: `Modules/SAO/docs/rag/MODULE.md` (the `TicketTimelineService` row of the developer table; one paragraph on the compacted entry)
- Modify: `docs/superpowers/plans/2026-10-20-core-versioning-rebuild.md` (tick Slice 9, link this plan)
- Modify: `docs/superpowers/plans/INDEX.md` (one line for this plan)

- [x] **Step 1: Update the SAO module docs** (developer table row and the paragraph after it); no user-facing docs change, the view is the existing one.

- [x] **Step 2: Run the module tests and Pint**

Run: `vendor/bin/pint --dirty` from the repository root, then `vendor/bin/pest Modules/SAO/tests`
Expected: Pint clean, SAO tests green. Record the counts in the delivery status.

- [x] **Step 3: Close the plan:** `status: completed`, a `## Delivery status` section with the commits, divergences, the regression counts, and a `**Documented in:**` line naming `Modules/SAO/docs/rag/MODULE.md`; tick Slice 9 in the parent plan; add the INDEX line.

- [x] **Step 4: Commit** (`docs(plans): close the SAO ticket timeline plan`)

---

## Decisions to confirm at review

- The compacted entry's time is the cut-off revision's, since the merged row that survives is the cut-off's (see the delivery status).
- The opening is never folded, even when the anchor is a later baseline; the anchor's own `created` rows stay.
- The entry carries no author (`system` in the view) and no body: the merged rows do not record who made each earlier change.
- The entry does not show a count of revisions folded: Core deletes those sets, so the number is not recoverable.

## Delivery status (2026-12-04): delivered

All three tasks are done, on the branch `feat/sao-ticket-timeline-compaction` of `getlaraplate/larasao`, not pushed yet:
- `e2101d3`: the fold of the compacted revisions in `TicketTimelineService` and `TimelineEntry::compacted()`, five tests;
- `8bdace3`: the timeline view, the five lang files, a Filament test;
- `d2618cc`: the module docs.

Regression: `Modules/SAO/tests`, 1024 passed and 1 skipped (2988 assertions). Type coverage at 100% for the two touched files. Pint clean.

Divergences from the plan:
- The compacted entry sits at the time of the cut-off revision, not at the earliest folded row's time: after a merged-diff compaction the surviving row is the cut-off's. The decision above is superseded by this.
- A snapshot compaction deletes the opening set, so the timeline has no `created` entry, and the compacted entry lists every column of the image, not only the changed ones.
- The tests write inside `DB::transaction`: Core captures a set atomically only when the write runs in an application transaction.
- The timeline sorts by whole seconds, so entries in the same second keep the comments first. The tests advance the clock between writes. Not changed here.
- A ticket compacted down to its opening alone has no test.

**Documented in:** `Modules/SAO/docs/rag/MODULE.md`.
