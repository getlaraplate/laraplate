# CRUD write path integrity

**Status:** Accepted (decisions confirmed by the maintainer on 2026-12-14)

**Date:** 2026-12-14

**Program:** Core generic CRUD, approvals, locking and the CMS `Content` aggregate. Follows `laracore#108` and `laracms#47`, which closed the first batch of defects found by a read-only comparison of the CRUD, database and query layers against a second framework of the same family.

## Problem

A read-only audit of the generic write path (`CrudController`, `CrudService`, `QueryBuilder`, `HasApprovals`, `HasLocks`, `HasTranslations`, `HasVersions`) found defects that share one cause: the guards of a record (approval, lock, pending deletion, optimistic lock) hang on a **dirty attribute** of the root model, and several writes change something that dirties nothing.

Already fixed and merged (`laracore#108`, `laracms#47`): error mapping of the CRUD controller, unknown sort property, primary key tiebreak on every list, the lock and pending-deletion guard on a relation-only update, and unpublishing a live `Content` needing approval. This spec records the decisions for what is left.

Verified defects still open:

1. The generic CRUD accepts `translations`, flat `title` and `slug`, and `valid_from` / `valid_to` in the payload, and discards them with a 200. The Vue form shows "Saved". `insert` ignores `relations`.
2. A change to the translations of a published `Content` writes live: nothing is dirty on the root, so no approval is captured. In a mixed edit the captured diff holds only the base columns and the translated text is lost.
3. With versioning off, an edit of the translations alone does not raise `lock_version`, against decision D23 of the aggregate history spec.
4. A relation sync (tags, categories, locations, contributors) on a live `Content` by a user who cannot approve is refused with 403 by `laracms#47`; it should be an approval request like every other change.
5. The permission `publish` is generated and read by the UI, but no backend code checks it.
6. The `relation` node of a list filter is applied to the main record, not to the related one.
7. A sort on a translated field (`translation.title`) builds a sub-select without the locale constraint and may return a record once per locale.
8. `Taxonomy` protects a live record with `valid_from ?? valid_to ?? false`, so clearing a date is not captured.
9. `DynamicEntity` (off by default): the `min:0` rule is inverted, and `isUnsigned()` is always false because the inspector drops the raw column type.
10. The CRUD delete route asks for the permission `forceDelete`. Checked on 2026-12-14: it is correct, see D8.

## Decisions

### D1. The generic CRUD writes translations, through the approval

The create and update payload accepts `translations`, a list of `{locale, <translatable fields>}`. The model receives them as pending translations (`HasTranslations`), written on `saved` as today. Rules already exist on `Content`, `Tag` and `Taxonomy`; the discarded keys of the request are named in `discarded_values` instead of silent.

Staging for approval: the pending translations are part of what a capture sees. `getDirtyForApproval()` folds them into one reserved key, `translations`, shaped `{locale: {field: value}}`; the original is the stored text of the same locales; applying an approved modification feeds the key back through the pending translations. A model with translations and approvals needs no override. `Comment` keeps its own fold of `body`.

`Content::requiresApprovalWhen()` then sees a translation change and asks for approval when the content is live or scheduled. A mixed edit is captured whole, translated text included. A translation-only edit raises `lock_version` on the root with versioning off as well (D23): the guard of the stale record sees it.

`insert` reads `relations` like `update`, after the create, with the same whitelist and permission checks.

Flat `title`, `slug`, `valid_from`, `valid_to` keep no rules on `Content`: `title` and `slug` belong to a translation, and the validity columns get rules together with D3.

### D2. A relation sync on a live record is an approval request

A relation sync that the approval gate would stop is captured as a modification instead of refused. The diff key is `relations`, shaped `{relation: [ids]}` (the desired membership of a `BelongsToMany`); the original is the current membership. Applying an approved modification runs the same `syncModelRelations`. The 403 introduced by `laracms#47` is removed. A user who approves keeps writing directly.

The lock and pending-deletion guards from `laracore#108` stay as they are: they refuse, they do not capture.

### D3. `publish` is enforced on the validity columns

A write that changes `valid_from` or `valid_to` of a model with `HasValidity` requires the permission `publish` on that model, through the CRUD (`Content` carries the columns in its rules) and through the Filament `publish` / `unpublish` table actions. The approval still decides whether the change is live; the permission decides who may ask. Superadmin and the wildcard follow the existing permission rules.

### D4. The `relation` filter node targets the same related record

`{relation: "tags", filters: {...}}` becomes one `whereHas` (or `whereDoesntHave` for the negated form) with all the child filters on the **same** related record, with the ACL and the column permissions of the related model applied. The node gets a `negate` flag. The documented limit in `ACL_SYSTEM.md` is removed. Facets and the AI tools use the same node.

### D5. Sort by a translated field is bound to the current locale

`translation.<field>` sorts through a sub-select restricted to the current locale, with the default locale as fallback where the model enables it, and `limit 1`. One record, one row.

### D6. `Taxonomy` follows `Content`

`Taxonomy` (an abstract model of Core; `Category` is its concrete subclass in CMS) takes the same live-protection logic as `Content` (`wasPublishedOrScheduled`, the stored state counts): clearing a date of a live taxonomy is captured.

### D7. `DynamicEntity` reads the signedness from the schema

The inspector keeps the raw column type and exposes `unsigned`. `DynamicEntity` adds `min:0` for an unsigned column and for nothing else; the inverted condition is fixed. Defaults and lengths from the schema are left to the feature that turns the entities on.

### D8. The delete route keeps asking for `forceDelete`

The maintainer asked for `delete`, assuming the route soft deletes. It does not: `/delete` runs `forceDelete()` on the record, and the soft delete is the `inactivate` operation, which already requires `delete` (`CrudService::doActivateOperation`, `CRUD_SYSTEM.md`). Moving `/delete` to `delete` would hand the permanent delete to anyone who may only deactivate. No code change; the docs say so in one sentence next to the route.

## Out of this change, planned

Ideas taken from the comparison, to be specified and built one by one, each its own task after the corrections:

- The impersonator recorded in the history entry when an administrator acts as another user.
- A slow query log with a configurable threshold, without bindings.
- An export of the personal data of one subject (CRM included), added to the right-to-erasure spec before its Task 2.
- Bulk operations returning the outcome of each record.

Not taken: saved queries (covered by `#[FilterScope]`), per-field review (possible with `requiresApprovalWhen`), per-column write permissions (no concrete case). Configurable notifications per entity and event are a product decision, not planned here.

## Consequences

- D1 and D2 change the shape of a `Modification` (`translations` and `relations` keys). Existing modifications keep their shape and still apply.
- D1 makes translation writes reachable over HTTP and through the AI tools. The approval staging and the `lock_version` rule ship in the same change, never apart.
- D3 changes who may call a route: it is announced in the module docs and the release notes.

**Built as:** D3 covers `Content` in the CRUD; the dates of a `Taxonomy` stay writable through the model and Filament only.
