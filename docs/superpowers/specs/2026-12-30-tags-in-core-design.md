# Tags in Core

**Status:** Approved 2026-12-30 by the maintainer, with the create migrations moved one minute later and no migration of existing data (T9, T10); built 2026-12-31, see the plan's delivery status

**Date:** 2026-12-30

## Problem

Tags live in the CMS (`Laraplate\CMS\Models\Tag`, `Helpers\HasTags`, tables `cms_tags`, `cms_tags_translations`, `cms_taggables`), but nothing in them is about contents: the pivot is polymorphic, the trait works on any model, and the type registry is open to every module. An application that installs Core alone cannot tag its records, and a module that wants tags must require the CMS.

One thing ties `Tag` to the CMS: the `contents()` relation. Only two CMS tests call it.

## What was read

Read in the code of Core and CMS on 2026-12-30; nothing was run.

- Four CMS models use `HasTags`: `Content`, `Category`, `Location`, `Contributor`. AI, CRM, ERP, MES, SAO and Shop use no tag.
- `cms/tags` is not a route: `/crud/{action}/{module}/{entity}` resolves it through `DynamicEntity::tryResolveModel()`, which looks for a model called `Tag` in the named module. Moving the class makes every `cms/tags` address a 404.
- Permission names carry the table: `default.cms_tags.select`. `permission:refresh` deletes the names no model produces, with their grants and ACLs. A permission that is not registered counts as allowed.
- `RelationGuard::relationOf()` accepts only a declared method, so a relation added from outside with `resolveRelationUsing()` cannot be used by an ACL filter.
- `CrudResponseCache::buildKey()` already has the path in the key, so `cms/tags` and `core/tags` never share an answer. Which tables an answer depends on is declared through `IDeclaresCacheDependencies`.

## Decision

- **T1. Core owns tags.** `Tag`, `TagTranslation`, the `Taggable` pivot and contract, `HasTags`, `TagTypeRegistry`, `TagTypeDefinition`, `TagFactory`, the Filament resource and the tag types endpoint move to the matching Core namespaces. Behaviour stays the same, rules included: a tag is one per locale and slug, whatever its type.
- **T2. Tables are `core_tags`, `core_tags_translations`, `core_taggables`**, with the same columns and keys. The enum cases `Tags`, `Taggables` and `TagsTranslations` move from `CMSTables` to `CoreTables` with the new values, and leave `CMSTables`: every table name is read from there. Index names follow the new table names. The morph index becomes `core_taggables_morph_idx`: the old name, `taggables_morph_idx`, has no table in it.
- **T3. `Tag::contents()` is removed, with no replacement.** Core cannot name `Content`, and a relation added from outside would be refused by `RelationGuard`. The contents of a tag are read from the other side: `Content::query()->whereHas('tags', …)`.
- **T4. What stays in the CMS:** the co-occurrence graph and `cms/insights/graph/tags`, `TagTranslationObserver` with `ReindexTaggedContentsJob`, the importers, the six registered types with their labels, and `select/cms/tags/{value}/{entity}`.
- **T5. `{module}/tags` keeps answering.** When a module has no `Tag` of its own, `{module}/tags` resolves to Core's `Tag` limited to the tags attached to at least one record of that module's models. Those models are `models(onlyModule: $module, filter: …)` with `class_uses_trait($class, HasTags::class)`, compared with `taggable_type` through `getMorphClass()`. A module with no such model answers 404, as today. The rule sits in the resolver, so list, detail, facets, aggregates and graph follow it with no route of their own. `App` counts as a module.
- **T6. `core/tags` is the full list**, and the only place where tags are written. The limited form refuses the generic writes through the existing `RestrictsCrudWrites` contract: a rename or a delete there would change tags other modules use too. A tag attached to nothing appears only in `core/tags`.
- **T7. The limit is not a permission.** It narrows a list. Who may read tags is still decided by `default.core_tags.select` and its ACLs, on both addresses.
- **T8. Cache.** The limited form declares `core_taggables` as a dependency, so attaching or detaching a tag refreshes the `{module}/tags` lists. The full list does not depend on it.
- **T9. The create migrations move and create the `core_*` tables.** The three files go from the CMS to Core and leave the CMS, each dated one minute later. Inside Core they create the tables of T2:
  - `2024_11_30_111503_create_tags_table.php`
  - `2024_11_30_111505_create_taggables_table.php`
  - `2025_01_17_232415_create_tags_translations_table.php`

  Laravel records a migration by its file name, whatever module it comes from. Under the old names an existing database would take them as already run and never create the tables; the new dates make `migrate` run them.
- **T10. No migration renames, copies or drops anything.** On an existing database `migrate` creates the `core_*` tables empty, and the three old CMS tables stay where they are, no longer used. `permission:refresh` follows at once: until it has run, the new permissions are not registered and count as allowed.
- **T11. Old class names load for one major version** of the CMS, through an autoloader the CMS registers. They live outside `app/Models`: an alias there would be discovered by `models()` and make `tags` ambiguous.
- **T12. The Filament page moves to `core/tags`.** `GET /app/core/tag-types` replaces `GET /app/cms/tag-types`; the old address answers the same for one major version.

## What breaks

- **CMS code outside this repository** that calls `$tag->contents()`, or an ACL whose filter names the `contents` relation of a tag. Such a filter fails closed. The upgrade guide says how to find both.
- **Clients that write through `cms/tags`** must write to `core/tags`. The public API and the frontend are in this group. Reads keep working.
- **Direct SQL** on the three old tables.
- **Existing databases.** Tags and their links stay in the old tables and do not appear in the application. Grants, ACLs, settings and history that name `cms_tags` do not pass to the new names: roles get their grants on tags again. The old tables are dropped by hand, when nobody needs them any more.

## Out of scope

- One tag per type, locale and name instead of per locale and slug. It changes the identity of a tag and the importers; it gets its own spec.
- Which modules a tag type is for. If an unattached tag should show in `{module}/tags`, the type registry is where that would go.
- Tags on the models of the other modules. They can use `HasTags` once this is done.

## Tests

Core, without the CMS installed: the tag model, the trait, the registry and the Filament page, with the tests that move from the CMS. `{module}/tags` returns only the tags of that module's records; a module with no tagged model gets 404; a module with its own `Tag` gets its own; writes are refused there and accepted on `core/tags`; the list changes when a tag is attached, with the response cache on; the caller's ACL applies on both addresses.

CMS: its tests keep passing with the new imports. On a new database `migrate` creates the three `core_*` tables and no `cms_tags*` or `cms_taggables` table, on SQLite and PostgreSQL. On a database with the old migrations on record it creates the `core_*` tables and leaves the old ones untouched. A role without the grant on tags is refused.

## Documentation

When built: `docs/rag/MODULE.md`, `docs/CRUD_SYSTEM.md` and a new `docs/UPGRADING_TAGS_TO_CORE.md` in Core; `README.md`, `docs/rag/MODULE.md` and both glossaries in CMS.
