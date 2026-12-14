---
status: open
module: core, cms
---
# CRUD Write Path Integrity Implementation Plan

> **For agentic workers:** execute task by task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Goal:** Close the open defects of the generic CRUD write path (translations discarded, relation sync and translation edits skipping the approval, unenforced `publish`, a filter node that targets the wrong record, an unbounded translated sort, `Taxonomy` and `DynamicEntity` gaps, the delete permission) and prepare the four ideas taken from the comparison.

**Architecture:** The guards of a record hang on a dirty root attribute. The fix is to make what a write changes visible to the capture instead of adding a guard per route: translations and relation membership join the change set the approval sees (`translations` and `relations` keys), and Core applies them back when a modification is approved. Core stays generic: `Content` and `Taxonomy` only decide when to ask.

**Tech Stack:** PHP 8.5, Laravel 13, Pest, Filament 5. Modules: `Core`, `CMS`.

**Spec:** `docs/superpowers/specs/2026-12-14-crud-write-path-integrity-design.md` (D1 to D8). **Follows:** `laracore#108`, `laracms#47`.

## Global Constraints

- Every PHP file starts with `declare(strict_types=1);`; explicit types; braces on every control structure; PHPDoc over inline comments; `#[Override]` on overrides; `final`, `readonly` where the surrounding code uses them. Never widen to `mixed`; type coverage stays at 100%.
- Core stays generic: no `Modules\CMS` class, table or relation name in `Modules/Core`.
- Tests first, seen red for the right reason, then green. Narrow runs: `vendor/bin/pest <file>` from `laraplate/`; Pint on the touched files only. Never run tests with a cached config (`bootstrap/cache/config.php` must not exist).
- Create migrations are edited in place when a schema change is needed (pre-stable); no alter migrations.
- Commits in `Modules/Core` and `Modules/CMS` (their own repositories); the plan and docs in `laraplate/`. Branch and pull request, never a direct commit to `master`; the maintainer merges. No `Co-Authored-By` line.
- Docs in the module the code lives in (`Modules/*/docs/` and `docs/rag/`), in English. Env vars, if any, in the module README.
- Submodule pointers of the stack root are left to the maintainer.

## Scope

**In:** Tasks 1 to 8, the corrections. Task 9 prepares the follow-up ideas with a spec each. Task 10 closes the plan.

**Out, named:** configurable notifications per entity and event (product decision); per-row capabilities in lists and the label declared on the model (not selected); saved queries, per-field review and per-column permissions (discarded by the audit).

## Review Focus

1. Task 6 changes the shape of what a capture stores and what an approval applies: an old `Modification` must still apply.
2. Task 6 and Task 7 together are the approval bypass: neither is complete without the other.
3. Task 8 changes what a client filter returns on a `relation` node.

---

### Task 1: The delete route asks for `delete` (D8)

**Files:** `Modules/Core` route or permission mapping of the CRUD delete (found with `rg forceDelete Modules/Core`), its tests, `Modules/Core/docs/CRUD_SYSTEM.md`, the role seeds if they key on the old name.

- [ ] Find where the delete route maps to `forceDelete` and why (history, comments).
- [ ] Write a test: a user with `delete` and without `forceDelete` can soft delete; a user with only `forceDelete` cannot; the permanent delete still asks for `forceDelete`. Watch it fail.
- [ ] Map the soft delete to `delete`; keep the permanent delete on `forceDelete`.
- [ ] Check seeds and existing tests for the old name and update them.
- [ ] Document the mapping in `CRUD_SYSTEM.md`.

### Task 2: `Taxonomy` follows `Content` (D6)

**Files:** `Modules/CMS/app/Models/Taxonomy.php`, `Modules/CMS/tests/Feature/Models/`.

- [ ] Write tests like the three added to `ContentLiveProtectionTest` for `Taxonomy`: unpublish of a live taxonomy, withdrawing the date of a scheduled one, an expired one staying expired. Watch them fail.
- [ ] Give `Taxonomy` the stored-state logic of `Content`; extract a shared concern only if the two classes end up with the same code.
- [ ] Run the `Taxonomy` and `Content` model tests.

### Task 3: Sort by a translated field is bound to the locale (D5)

**Files:** `Modules/Core/app/Services/Crud/QueryBuilder.php` (`orderByToOneRelation`), `Modules/Core/tests/Feature/Crud/`.

- [ ] Write a test: a model with two translations, sort by `translation.<field>`, assert one row per record and the order of the current locale. Watch it fail on the driver the suite uses; if sqlite cannot show it, assert on the SQL.
- [ ] Constrain the sub-select to the current locale (default locale as fallback where the model enables it) with `limit 1`.
- [ ] Run `ListRequestBoundsTest` and the QueryBuilder integration tests.

### Task 4: `DynamicEntity` reads the signedness from the schema (D7)

**Files:** `Modules/Core/app/Helpers/Inspector` (the `Column` and the inspector that builds it), `Modules/Core/app/Models/DynamicEntity.php`, `InspectorCoreTest.php`, `DynamicEntity` tests.

- [ ] Write tests: an unsigned integer column gets `min:0`, a signed one does not, a varchar gets neither; `isUnsigned()` is true for `int unsigned`. Watch them fail.
- [ ] Keep the raw type in the inspector and expose `unsigned`; fix the inverted condition in `DynamicEntity`.
- [ ] Update `InspectorCoreTest.php`, which pins the old behaviour, and say so in the commit message.
- [ ] Check that a `DynamicEntity` survives serialization (`unserialize(serialize($entity))->getRules()`); write the test, fix only if it is red.

### Task 5: `publish` is enforced on the validity columns (D3)

**Files:** `Modules/Core` (`HasValidity`, the permission checks of the CRUD, `Filament/Utils/HasTable.php` publish and unpublish actions), `Modules/CMS` rules of `Content` and `Taxonomy`, tests, `ACL_SYSTEM.md`.

- [ ] Write tests: a user with `update` and without `publish` is refused (403) when the payload changes `valid_from` or `valid_to`; with `publish` it goes through the approval as today; a payload that does not touch the columns needs no `publish`. Same for the Filament actions. Watch them fail.
- [ ] Give `valid_from` and `valid_to` rules on `Content` and `Taxonomy` (date, `valid_to` after `valid_from`) so that the CRUD carries them.
- [ ] Enforce the permission where the change is detected, for every route that writes the columns.
- [ ] Document the permission in `ACL_SYSTEM.md` and the module docs.

### Task 6: Translations are written by the CRUD and staged for approval (D1)

**Files:** `Modules/Core/app/Services/Crud/CrudService.php` (`insert`, `update`), `Modules/Core/app/Models/Concerns/HasTranslations.php`, `HasApprovals.php`, `HasVersions` / the optimistic lock, `Modules/CMS/app/Models/Content.php`, `Tag.php`, `Taxonomy.php`, their tests, `CRUD_SYSTEM.md`, `MODULE.md` of both modules.

- [ ] Write the red tests, each for one behaviour: (a) PATCH of a content with `translations` writes the text and a 200 that does not lie; (b) a key the request carries and the model does not take is named in `discarded_values`; (c) a translation-only edit of a live content by a non-approver is captured, nothing written; (d) a mixed edit is captured whole, translated text included; (e) approving it writes both; (f) with versioning off a translation-only edit raises `lock_version`; (g) `insert` with `relations` attaches them; (h) a modification stored before this change still applies.
- [ ] Add `fillTranslations()` to `HasTranslations`: only translatable fields, only locales the application knows, into the pending translations.
- [ ] `CrudService` hands `translations` to the model on insert and update; `insert` runs the relation sync after the create.
- [ ] Fold the pending translations into `getDirtyForApproval()` as the reserved `translations` key; teach `captureSave` and `applyModificationChanges` the key (original from the stored rows, apply through `fillTranslations`). `Comment` keeps its `body` fold.
- [ ] `Content::requiresApprovalWhen()` treats a translation change like any live change.
- [ ] Raise `lock_version` on the root for a translation-only edit with versioning off.
- [ ] Run the approvals, translations, versioning and CRUD suites of Core, the CMS model and controller tests that name approvals, translations or contents.

### Task 7: A relation sync on a live record is an approval request (D2)

**Files:** `Modules/Core/app/Models/Concerns/HasApprovals.php`, `CrudService.php` (`update`, `assertRelationSyncAllowed`), `Modules/CMS/app/Models/Content.php`, `ContentRelationsSyncGuardTest.php`, `CRUD_SYSTEM.md`.

- [ ] Rewrite the red test of the live content: a non-approver syncing relations gets 202 and a pending modification whose diff holds `relations`, and the pivot is unchanged; an approver writes directly; the lock (423) and the pending deletion (409) still refuse.
- [ ] Capture the desired membership per relation under the reserved `relations` key (original: current ids); apply an approved modification through the same `syncModelRelations`.
- [ ] Remove the 403 of `requiresApprovalForRelationSync` and its docs; keep the hook only if the capture still needs a decision from the model.
- [ ] Run the relation sync tests of Core and CMS.

### Task 8: The `relation` filter node targets the same related record (D4)

**Files:** `Modules/Core/app/Casts/ListRequestData.php`, `Modules/Core/app/Services/Crud/QueryBuilder.php`, `Modules/Core/app/Rules/QueryBuilder.php`, `RelationFilter`, `CrudService.php` (the aggregate refusal), `ACL_SYSTEM.md`, `CRUD_SYSTEM.md`, tests.

- [ ] Write red tests: two filters inside one `relation` node match the same related record (a record with the two conditions on two different tags is not returned); `negate` returns the records with no such related record; the ACL of the related model is applied; facets and the AI list tool take the same node.
- [ ] Compile the node to one `whereHas` / `whereDoesntHave` with its children; add `negate` to the rule.
- [ ] Drop the documented limit and the refusal that only the aggregate had.
- [ ] Run the QueryBuilder, ListRequest, facets and aggregate suites.

### Task 9: The follow-up ideas get a spec each

Not built in this plan. Each becomes its own spec and plan when the maintainer picks it up; this task only writes the specs.

- [ ] Impersonator in the history entry (extends the versioning spec).
- [ ] Slow query log with a configurable threshold and no bindings.
- [ ] Personal data export per subject: add it to the right-to-erasure spec before its Task 2.
- [ ] Bulk operations with the outcome of each record.

### Task 10: Documentation and closing

- [ ] `CRUD_SYSTEM.md`: translations in the payload, the `translations` and `relations` keys of a modification, the `negate` filter, the delete permission.
- [ ] `ACL_SYSTEM.md`: `publish`, the relation node.
- [ ] `Modules/CMS/docs/rag/MODULE.md` and `Modules/Core/docs/rag/MODULE.md`: the behaviour that changed.
- [ ] Full runs of the touched areas, `pest --type-coverage --min=100`, Pint.
- [ ] Ask the maintainer whether to cut a release after reading the last tags and `scripts/version.sh <target> --dry-run`.
- [ ] Mark the plan `status: completed`, add the delivery status and the `**Documented in:**` line.
