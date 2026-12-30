---
status: open
module: core, cms
created_on: 2026-12-30
---
# Tags in Core Implementation Plan

> **For agentic workers:** execute task by task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Goal:** Tags belong to Core, every module can use them, and an existing CMS database moves over with its links, grants and history.

**Architecture:** The tag classes move to Core with their behaviour unchanged. `{module}/tags` keeps answering through one rule in the entity resolver: Core's `Tag`, limited to the tags of that module's records and closed to generic writes. The CMS keeps what is about contents, loads the old class names through its own autoloader, and owns the migration that moves the data.

**Tech Stack:** PHP 8.5, Laravel 13, Filament 5, Pest. Modules: `Core`, `CMS`.

**Spec:** `docs/superpowers/specs/2026-12-30-tags-in-core-design.md` (T1 to T13).

## Global Constraints

- Every PHP file starts with `declare(strict_types=1);`; explicit types, closure parameters included; braces on every control structure; `final`, `readonly`, `#[Override]` where siblings use them; type coverage stays at 100%, never widened to `mixed`.
- Core stays generic: no CMS class or table name in `Modules/Core`, tests included.
- Tables: `core_tags`, `core_tags_translations`, `core_taggables`, always through `CoreTables`. Morph index `core_taggables_morph_idx`.
- The three create migrations move from the CMS to Core with the same file names, dates included, and create the `core_*` tables there. The `cms_*` tables are dropped after the copy.
- Behaviour of a tag does not change: one live tag per locale and slug, whatever its type.
- Tests first, seen red for the right reason. `php artisan test --compact <path>` from `laraplate/`, never with a cached config. No class declared inside a test file. Pint on explicit files, from the `laraplate` root.
- Commits in `Modules/Core` and `Modules/CMS`, one branch and one pull request each, never a direct commit to `master`; the maintainer merges. The two are merged and released together: between them the application has two models called `Tag`. No `Co-Authored-By` line. No version, changelog or tag by hand. Submodule pointers are left to the maintainer.

## Review Focus

1. After the migration, a role that could not read or delete tags still cannot: an unregistered permission counts as allowed, so one forgotten rename opens access.
2. `permission:refresh` run before the migration must not cost any role its grants.
3. A new tag after the migration must not reuse an id already taken (PostgreSQL and Oracle sequences).
4. `cms/tags/{id}` for a tag used only by another module must answer 404, not the tag.
5. An installation with Core and no CMS must migrate, seed and serve `core/tags`.

---

### Task 1: The tag model in Core

**Files:**
- Create: `Modules/Core/app/Models/Tag.php`, `app/Models/Translations/TagTranslation.php`, `app/Models/Pivot/Taggable.php`, `app/Contracts/Taggable.php`, `app/Helpers/HasTags.php`, `app/Services/TagTypeRegistry.php`, `app/Services/TagTypeDefinition.php`, `database/factories/TagFactory.php`
- Move from the CMS, same file names: `Modules/Core/database/migrations/2024_11_30_111403_create_tags_table.php`, `2024_11_30_111405_create_taggables_table.php`, `2025_01_17_232315_create_tags_translations_table.php`
- Modify: `Modules/Core/app/Enums/CoreTables.php`, `app/Providers/CoreServiceProvider.php`, `tests/Unit/Architecture/PolymorphicColumnsAreClassifiedTest.php`, `tests/Integration/Architecture/PersonalColumnsAreClassifiedTest.php`
- Create: `Modules/Core/stubs/App/Models/TaggedNote.php`, a taggable fixture in `App\Models` like the ones `tests/Support/AppDynamicEntities.php` uses, its table created by the tests
- Test: `Modules/Core/tests/Feature/Tags/TagTest.php`, `TaggablePivotTest.php`, `HasTagsTest.php`, `tests/Unit/Services/TagTypeRegistryTest.php`

**Interfaces:**
- Produces: `CoreTables::Tags`, `CoreTables::TagsTranslations`, `CoreTables::Taggables`; `Laraplate\Core\Models\Tag` with every public method of the CMS class except `contents()`; `Laraplate\Core\Helpers\HasTags`; `Laraplate\Core\Contracts\Taggable`; `TagTypeRegistry` bound as a singleton in Core.

- [ ] **Step 1: Failing tests.** Bring over the tag tests of the CMS that name no CMS model (`TagTest`, `TaggablePivotTest`, `HasTagsTest`, `TagTypeRegistryTest`), on the fixture model. Leave out the two that call `contents()`. Add `it('finds the contents of a tag from the tagged side')`: `Fixture::query()->whereHas('tags', …)` returns the tagged record only.
- [ ] **Step 2: Run and see them fail.** Expected: FAIL, class not found.
- [ ] **Step 3: Implement.** Copy the classes, change namespace and table enum, drop `contents()`. The migrations keep file names, columns and keys of the CMS ones and change only the enum and the morph index name; `liveUniqueIndex()` on `(locale, slug)` and `fuzzyIndex()` on `name` included.
- [ ] **Step 4: Classify the columns** in the two architecture tests: `create_taggables_table:taggable` names Core's `HasTags`; `core_tags_translations.name` takes the place of `cms_tags_translations.name`.
- [ ] **Step 5: Run** the new tests and `Modules/Core/tests/Unit/Architecture`. Expected: PASS. Run the migrations on PostgreSQL too, up and down.
- [ ] **Step 6: Commit** in `Modules/Core`: `feat(tags): tags, their types and the HasTags trait`.

### Task 2: The tags of one module

**Files:**
- Modify: `Modules/Core/app/Models/Tag.php`, `app/Models/DynamicEntity.php`, `app/Services/DynamicEntityService.php`
- Test: `Modules/Core/tests/Feature/Crud/ModuleTagsTest.php`, `tests/Integration/Models/DynamicEntityTest.php`

**Interfaces:**
- Produces: `Tag::taggableClassesOf(string $module): array` (`list<class-string<Model>>`), static; `Tag::limitedToModule(string $module): static`; `Tag` implements `RestrictsCrudWrites` and `IDeclaresCacheDependencies`.

- [ ] **Step 1: Failing tests** in `ModuleTagsTest`, with the fixture model discovered through `HelpersCache::setModels()` and module `app`:
  - `it('lists only the tags attached to the records of the module')`: two tags, one attached; `app/tags` returns one, `core/tags` returns both.
  - `it('does not show the detail of a tag the module does not use')`: 404.
  - `it('answers 404 for a module with no taggable model')`.
  - `it('refuses insert, update, delete, restore and revert on the tags of a module')`: refused with `CrudWriteNotAllowedException`, row unchanged; the same calls succeed on `core/tags`.
  - `it('counts only the tags of the module in facets and aggregates')`.
  - `it('applies the ACL of the caller on both addresses')`: an ACL on `type` hides the same tag from `app/tags` and `core/tags`.
  - `it('refuses a caller without the select permission on both addresses')`, with the permission registered.
  - `it('refreshes the cached list of the module when a tag is attached or detached')`, response cache on.
- [ ] **Step 2: Failing test** in `DynamicEntityTest`: `it('prefers the Tag a module owns over the one of Core')`.
- [ ] **Step 3: Run and see them fail.** Expected: FAIL.
- [ ] **Step 4: Implement the rule.** `tryResolveModel()` returns `Tag::class` when a module was given, no model matched, the entity is `tag` or `tags`, and `taggableClassesOf($module)` is not empty. `DynamicEntityService::resolve()` then returns `limitedToModule($module)`, unless the module is Core. No other caller changes.
- [ ] **Step 5: Implement the limit.** `limitedToModule()` keeps the morph classes on the instance. `newQuery()` adds `whereIn` on the key with a subquery on `core_taggables` when the limit is set. Hydrated tags do not carry it. `deniedCrudWrites()` returns every generic write when limited and none otherwise; `cacheDependencyTables()` returns `core_taggables` when limited and nothing otherwise.
- [ ] **Step 6: Run** both files, then `Modules/Core/tests/Feature/Crud`. Expected: PASS.
- [ ] **Step 7: Commit** in `Modules/Core`: `feat(tags): the tags of one module at {module}/tags`.

### Task 3: The page and the types endpoint

**Files:**
- Create: `Modules/Core/app/Filament/Resources/Tags/` (resource, three pages, `TagForm`, `TagTypeOptions`, `TagsTable`), `app/Http/Controllers/TagTypesController.php`
- Modify: `Modules/Core/routes/web.php`, `lang/{en,it,de,es,sl}/app.php`
- Test: `Modules/Core/tests/Feature/Filament/Tags/`, `tests/Feature/Controllers/TagTypesControllerTest.php`

**Interfaces:**
- Consumes: `Tag`, `TagTypeRegistry` from Task 1.
- Produces: `Laraplate\Core\Filament\Resources\Tags\TagResource`, slug `core/tags`, group `app.navigation.core`; `GET /app/core/tag-types`, name `core.tag-types.index`, `auth` middleware.

- [ ] **Step 1: Failing tests.** Bring over the CMS tests of the page (`TagsTableTest`, `TagsTypeColumnTest`, `TagSlugValidationTest`, `TagsListOrderTest`, `TagTypeFieldTest`, `TagTypeOptionsTest`). Add `it('lists the registered types with label and icons')` and `it('refuses a guest')` for the endpoint.
- [ ] **Step 2: Run and see them fail.** Expected: FAIL.
- [ ] **Step 3: Implement.** The labels of the page (`tags`, `tag`, `tagPosition`) go in Core's language files, in all five languages. The six `tag_types` labels stay in the CMS. Give the route a path that `/crud/{action}/{module}/{entity}` cannot take.
- [ ] **Step 4: Run** the tests. Expected: PASS.
- [ ] **Step 5: Commit** in `Modules/Core`: `feat(tags): the tags page and the tag types endpoint`.

### Task 4: The CMS uses the tags of Core

**Files:**
- Delete: the CMS classes moved in Tasks 1 and 3, `CMSTables::Tags`, `Taggables` and `TagsTranslations`, the three create migrations (they live in Core now, under the same names), the tests that moved
- Create: `Modules/CMS/app/Support/ClassesMovedToCore.php`
- Modify: `Content`, `Category`, `Location`, `Contributor`, `TagTranslationObserver`, `ReindexTaggedContentsJob`, `TagCoOccurrenceService`, `CmsApplicationContentRetrievalProvider`, the tag and content importers, `TagUpserter`, `TagMatcher`, both seeders, `ContentFactory`, `CMSServiceProvider`, `routes/web.php`, `database/migrations/2026_12_19_100000_rename_stored_cms_class_names.php`
- Test: `Modules/CMS/tests/Feature/Support/ClassesMovedToCoreTest.php`, `tests/Feature/Controllers/TagCrudApiTest.php`

**Interfaces:**
- Consumes: everything Tasks 1 to 3 produce.
- Produces: `ClassesMovedToCore::MAP` (`array<string, class-string>`, old name to new) and `ClassesMovedToCore::register(): void`.

- [ ] **Step 1: Failing tests.** `it('loads each moved class by its old name')` over the whole map: `Models\Tag`, `Models\Translations\TagTranslation`, `Models\Pivot\Taggable`, `Contracts\Taggable`, `Helpers\HasTags`, `Services\TagTypeRegistry`, `Services\TagTypeDefinition`. `it('discovers one Tag model')`: `models()` holds Core's `Tag` once and nothing from the old name. In `TagCrudApiTest`: `cms/tags` lists a tag of a content, does not list a tag of nothing, and refuses an insert; the old writes move to `core/tags`.
- [ ] **Step 2: Run and see them fail.** Expected: FAIL.
- [ ] **Step 3: Switch the CMS over.** Register the map with `spl_autoload_register()` in `CMSServiceProvider::register()`, aliasing on first use. Keep registering the six types. Keep `GET /app/cms/tag-types`, served by Core's controller. The 2026-12-19 migration names `cms_taggables` as a string now, since the enum case is gone.
- [ ] **Step 4: Search for leftovers:** `grep -rnE 'CMS\\+(Models\\+(Tag|Pivot\\+Taggable|Translations\\+TagTranslation)|Helpers\\+HasTags|Contracts\\+Taggable)|CMSTables::Tag|->contents\(\)' Modules/CMS`. Only the map and unrelated `contents()` relations remain.
- [ ] **Step 5: Run** the CMS tests that name tags, then the whole CMS suite once. Expected: PASS.
- [ ] **Step 6: Commit** in `Modules/CMS`: `refactor(tags)!: use the tags of Core`.

### Task 5: Moving an existing database

**Files:**
- Create: `Modules/CMS/database/migrations/2026_12_31_100000_move_tags_to_core.php`, `Modules/CMS/app/Support/TagsToCoreMove.php`
- Test: `Modules/CMS/tests/Feature/Migrations/MoveTagsToCoreTest.php`

**Interfaces:**
- Consumes: `CoreTables`, `Laraplate\Core\Database\Copy\SequenceSync::sync(string $table)`.
- Produces: `TagsToCoreMove::run(Connection $connection): void`.

- [ ] **Step 1: Failing tests**, each on old tables created and filled by the test:
  - `it('creates the tables of Core on a database that has the three create migrations on record')`.
  - `it('keeps tags, translations and links with their ids')`, a soft-deleted tag included; the old tables are gone.
  - `it('gives the next tag a free id')`.
  - `it('keeps the grants and the ACLs of every role')`: same permission ids, new names, no `cms_tags` name left; a role without `delete` is still refused.
  - `it('replaces permissions a refresh created too early')`: new names present and unused; the old ones keep their grants under the new name.
  - `it('stops when a permission exists under both names and both are in use')`: throws, naming the permission; nothing is dropped.
  - `it('keeps the per-model settings an administrator changed')`.
  - `it('keeps the history of a tag readable')`: a version written under the old class is returned by the tag's history.
  - `it('rewrites the table prefix in ACL filters')`: `cms_tags.type` becomes `core_tags.type`; `cms_contents.type` stays.
  - `it('stops when both the old and the new tables hold tags')`.
  - `it('does nothing on a new database and on a second run')`.
- [ ] **Step 2: Run and see them fail.** Expected: FAIL.
- [ ] **Step 3: Implement**, in this order: return when `cms_tags` does not exist; check for both conflicts before any write; when `core_tags` does not exist, run `up()` of the three create migrations of Core, because `migrate` skips them on a database that has their names on record; copy the three tables with `insertUsing()` on explicit columns, leaving generated ones out; `SequenceSync`; the renames of the spec's table; drop `cms_taggables`, `cms_tags_translations`, `cms_tags`. SQL Server needs `IDENTITY_INSERT` on around the copy of the two tables with an id. ACL filters are decoded and re-encoded, never edited as text. Flush the permission and settings caches at the end. `down()` does nothing and says so: going back means restoring the backup.
- [ ] **Step 4: Run** on SQLite and on PostgreSQL. Expected: PASS on both.
- [ ] **Step 5: Run the upgrade once by hand** on a scratch PostgreSQL database: `master` of both modules, seed, switch to the branches, `migrate`, `permission:refresh`. Record here the count of tags, links and grants before and after.
- [ ] **Step 6: Commit** in `Modules/CMS`: `feat(tags): move existing tags to the tables of Core`.

### Task 6: Documentation and gates

**Files:**
- Create: `Modules/Core/docs/UPGRADING_TAGS_TO_CORE.md`
- Modify: `Modules/Core/docs/CRUD_SYSTEM.md`, `docs/rag/MODULE.md`, `docs/rag/API_ACCESS_CONTROL.md`, `docs/rag/CACHE_LABELS_DEVELOPER.md`, `docs/rag/GLOSSARY.md`; `Modules/CMS/README.md`, `docs/rag/MODULE.md`, `docs/GLOSSARY.md`, `docs/rag/GLOSSARY.md`; `laraplate/phpstan-baseline.neon`

- [ ] **Step 1: Core docs:** how a model becomes taggable, how a module registers its types, what `{module}/tags` returns and refuses, and that the limit is not a permission.
- [ ] **Step 2: Upgrade guide:** the order (maintenance, Core and CMS together, `migrate`, `permission:refresh`), the backup, what to search for in one's own code and ACLs (`contents`), where clients write now, when the old names go away.
- [ ] **Step 3: CMS docs:** tags come from Core; what stays in the CMS.
- [ ] **Step 4: Gates:** `composer test:type-coverage`, static analysis with the baseline entries of the moved files updated, `Modules/Core/tests/Integration/CoreRagModuleDocumentationTest.php`, both module suites.
- [ ] **Step 5: Core alone:** install Core without the CMS in a fresh application (`scripts/fresh-app`), migrate, seed, and read `core/tags`. Record the result here.
- [ ] **Step 6: Commit** in each repository: `docs(tags): tags belong to Core`.
- [ ] **Step 7: Close the plan** with its delivery status and `**Documented in:**` line, then ask the maintainer about the releases. The CMS change is breaking and needs the Core release that has tags.
