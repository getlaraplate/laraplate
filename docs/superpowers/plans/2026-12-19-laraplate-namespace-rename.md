---
status: completed
module: core, cms, ai, erp, mes, sao, shop, crm
---
# Laraplate as a package, phase 2: namespace rename. Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Goal:** Move the eight Laraplate modules from `Modules\<Name>` to `Laraplate\<Name>`, with every site that derives a module from a class, a path or a configured root going through one resolver, stored class names rewritten, and old names still loadable from queues and caches.

**Architecture:** Everything that must survive the rename is built and tested first, while the code is still under `Modules\`: a resolver that reads the root each module declares, the migration of every dynamic site onto it, an architecture gate, a fallback autoloader, a rewriter of stored class names and the data migrations that use it. Baseline snapshots of the Swagger documents and of the model tables are taken before any change. Then a scripted text replacement does the rename in one step across nine repositories, and the snapshots prove nothing else moved. The importers follow, then the documentation.

**Tech Stack:** PHP 8.5, Laravel 13, Pest 5, nikic/php-parser for the architecture gate, `nwidart/laravel-modules` 13.6.1. Repositories: `laraplate`, `laracore`, `laracms`, `laraai`, `laraerp`, `larames`, `larasao`, `larashop`, `laracrm`, `laraplate-importers`.

**Spec:** `../docs/superpowers/specs/2026-12-19-laraplate-as-package-design.md` at the stack root, decision 2 ("The namespace boundary"), the phasing item 2 and the section "Releases".

## Global Constraints

- Branch `laraplate-as-package` in every repository this plan touches, the same name everywhere. Never commit on a default branch. Nothing is merged and nothing is released at the end of this plan: one major release follows the whole work, after the maintainer confirms it (spec, "Releases").
- Only the root namespace changes. Module names, table prefixes, configuration keys, class names, package names and routes stay as they are.
- `config('modules.namespace')` stays `Modules`: it is where the application author's generated modules go.
- The rename is a scripted text replacement, not Rector. Rector 2.9.4 has no namespace rename rule.
- Dated records stay as written: everything under `docs/superpowers/`, `docs/plans/`, `.cursor/plans/`, `.kiro/specs/`, and every `CHANGELOG.md`.
- Core stays generic: no CMS or ERP table or class name in `Modules/Core`. Each module rewrites the stored names of its own tables. The list of the eight Laraplate module names is data that Core may hold.
- Every PHP file: `declare(strict_types=1);`, explicit types, braces, `#[Override]` on overrides, `final` and `readonly` where the surrounding code uses them. Type coverage stays at 100%: `composer test:type-coverage`.
- Tests first. Narrow runs from `laraplate/`: `vendor/bin/pest <path>`. Before each commit: `vendor/bin/pint --dirty --format agent`.
- No new dependency.
- The host runs with every module checked out under `Modules/*` on the branch `laraplate-as-package`, and with `composer install` done.

## Review Focus

1. A model's table name changes because `HasPrefixedTableName` takes the module from `class_module()`, which today only knows `Modules\`. Expected: every table name identical before and after. Pinned by the model-table snapshot of Task 1, compared in Task 8.
2. An application module named like a Laraplate module, for example its own `Modules\Shop` while Laraplate's Shop is not installed. Expected: its classes are not aliased and its stored names are not rewritten. Pinned in Tasks 5 and 6.
3. Values that are not Laraplate's in a morph column: `App\Models\User`, `Modules\Blog\Models\Post`, an opaque label such as the ERP `source_type`. Expected: untouched by the rewriter. Pinned in Task 6.
4. A job queued before the deploy, serialised with `Modules\Core\...`, processed after it. Expected: it runs as the new class. Pinned in Task 5.
5. The rename script or a data migration run twice. Expected: the second run changes nothing. Pinned in Tasks 6 and 7.

---

### Task 1: Baseline snapshots

**Files:**
- Create: `Modules/Core/tests/Feature/NamespaceRename/SwaggerDocumentsStayStableTest.php`, `Modules/Core/tests/Feature/NamespaceRename/ModelTablesStayStableTest.php`
- Create (generated): `Modules/Core/tests/Fixtures/namespace-rename/swagger/<Module>.json` for every module with a committed `resources/swagger/<Module>-swagger.json` (Core, CMS, AI, ERP, MES, SAO) and for `App`; `Modules/Core/tests/Fixtures/namespace-rename/model-tables.json`

**Interfaces:**
- Produces: the two fixtures, compared again in Task 8. Each test writes its fixture when the environment variable `NAMESPACE_RENAME_BASELINE=1` is set, and compares otherwise.

- [x] **Step 1: Create the branch** `laraplate-as-package` in the ten repositories, from each default branch. Check out the module branches inside `laraplate/Modules/*`.
- [x] **Step 2: Run the whole suite** on the untouched branch: `php artisan test --compact`, then `composer test:types`. Expected: green. A red result is recorded and fixed on the default branch first, not here.
- [x] **Step 3: Write `SwaggerDocumentsStayStableTest`.** A dataset of the module names above plus `App`. For each, run the Core Swagger command with `--module=<name> --format=json --output=<temp file>`, as `tests/Feature/Console/SwaggerGenerateCommandTest.php` does, decode the result and compare it with the decoded fixture using `toBe()`. With `NAMESPACE_RENAME_BASELINE=1`, write the fixture instead, pretty-printed.
- [x] **Step 4: Write `ModelTablesStayStableTest`.** Build a map from `models(false)`: key `<module>:<class name after the module root>`, value `(new $class)->getTable()`. Take the module and the class name after the root from the namespace text itself, `Modules\<Name>\` or `Laraplate\<Name>\`, so the key is identical before and after the rename. Abstract classes are skipped. Compare with the fixture using `toBe()`, or write it under `NAMESPACE_RENAME_BASELINE=1`.
- [x] **Step 5: Generate the fixtures.** Run: `NAMESPACE_RENAME_BASELINE=1 vendor/bin/pest Modules/Core/tests/Feature/NamespaceRename`. Then run `vendor/bin/pest Modules/Core/tests/Feature/NamespaceRename` without it. Expected: PASS, and `git status` shows only the new tests and fixtures.
- [x] **Step 6: Commit** in `Modules/Core`: `test(core): baseline snapshots for the namespace rename`.

### Task 2: The module namespace resolver

**Files:**
- Create: `Modules/Core/app/Contracts/IModuleNamespaceResolver.php`, `Modules/Core/app/Support/ModuleNamespaceResolver.php`
- Modify: `Modules/Core/app/Providers/CoreServiceProvider.php`, `Modules/Core/app/Helpers/helpers.php`
- Test: `Modules/Core/tests/Unit/Support/ModuleNamespaceResolverTest.php`, `Modules/Core/tests/Unit/Helpers/ClassModuleTest.php`

**Interfaces:**
- Produces `IModuleNamespaceResolver`:
  - `rootOf(string $module): string`, the namespace root without a trailing separator, for example `Modules\CMS` today and `Laraplate\CMS` after Task 8;
  - `classIn(string $module, string $relative): string`, which returns `rootOf($module) . '\' . ltrim($relative, '\')`;
  - `moduleOfClass(string $class): ?string`, the module whose root is the longest prefix of `$class` followed by `\`, among all installed modules, enabled or not;
  - `moduleOfPath(string $path): ?string`, the module whose `getPath()` contains the real path of `$path`.
- `ModuleNamespaceResolver` is `final`, takes `Nwidart\Modules\Contracts\RepositoryInterface`, and is bound as a singleton to the contract in `CoreServiceProvider::register()`.
- Root of a module: the key of its own `composer.json` `autoload.psr-4` whose directory is the module's app folder (`config('modules.paths.app_folder')`). Fallback: `config('modules.namespace') . '\' . <studly name>`. Memoised per module in the instance.

- [x] **Step 1: Write the failing tests.** In `ModuleNamespaceResolverTest`, build two module directories in a temporary path, `Blog` with `composer.json` mapping `"Acme\\Blog\\": "app/"` and `Shop` with no `composer.json`, and a repository fake that returns them. Assertions:
  - `rootOf('Blog')` is `Acme\Blog`, and `rootOf('Shop')` is `Modules\Shop`;
  - `classIn('Blog', 'Models\Post')` is `Acme\Blog\Models\Post`;
  - `moduleOfClass('Acme\Blog\Models\Post')` is `Blog`, `moduleOfClass('Acme\BlogExtra\X')` is null, `moduleOfClass('App\Models\User')` is null;
  - `moduleOfPath(<Blog dir>/app/Models/Post.php)` is `Blog`, and a path outside both is null.

  In `ClassModuleTest`, with the fake bound to the contract: `class_module('Acme\Blog\Models\Post')` is `Blog`, `class_module('App\Models\User')` is `App`, `class_module(new stdClass)` is `App`; `file_module(<Blog dir>/app/X.php)` is `Blog`, `file_module('/elsewhere/X.php')` is `App`.
- [x] **Step 2: Run them.** `vendor/bin/pest Modules/Core/tests/Unit/Support/ModuleNamespaceResolverTest.php Modules/Core/tests/Unit/Helpers/ClassModuleTest.php`. Expected: FAIL, the contract does not exist.
- [x] **Step 3: Implement** the contract, the resolver and its binding. Make `class_module(string|object $class): string` and `file_module(string $file): string` thin callers that answer `App` when the resolver answers null. Delete the second `class_module()` definition near the end of `helpers.php`: it never loads, because the first one is declared first.
- [x] **Step 4: Run** the two tests, then `vendor/bin/pest Modules/Core/tests`. Expected: PASS. The architecture test `LongLivedWorkerSafetyTest` stays green.
- [x] **Step 5: Commit** in `Modules/Core`: `feat(core): resolve module namespaces from what each module declares`.

### Task 3: Runtime sites on the resolver

**Files:**
- Modify: `Modules/Core/app/Overrides/ModuleServiceProvider.php`, `Modules/Core/app/Console/ModuleSeedCommand.php`, `Modules/Core/app/Helpers/helpers.php` (`models()`, `controllers()`), `Modules/Core/database/seeders/CoreDatabaseSeeder.php` (`moduleForModel()`), `Modules/Core/app/Services/DynamicContentsService.php`, `Modules/Core/app/Models/Entity.php`, `Modules/Core/app/Enums/Concerns/HasModuleTablesUtils.php`, `Modules/Core/app/Seeding/SeedGraphBuilder.php`, `Modules/Core/app/Services/ApprovalNotificationService.php`, `Modules/AI/app/Services/FeatureModuleGate.php`
- Test: `Modules/Core/tests/Unit/Overrides/ModuleServiceProviderNamespaceTest.php`, `Modules/Core/tests/Unit/Console/ModuleSeedCommandSeederNameTest.php`, `Modules/Core/tests/Unit/Services/DynamicContentsServiceModuleClassTest.php`, plus a test per remaining file next to its existing tests

**Interfaces:**
- Consumes: `IModuleNamespaceResolver` from Task 2.
- Produces: `ModuleServiceProvider::providerNamespace(): string` (protected), `ModuleServiceProvider::commandClassesIn(string $commandsSubpath): array` (protected, the renamed `inspectFolderCommands`), and `ModuleSeedCommand::getSeederName($name)` and `getSeederNames($name)` overridden, both through the resolver.

- [x] **Step 1: Write the failing tests,** with a resolver fake whose `rootOf('Blog')` is `Acme\Blog`:
  - `providerNamespace()` of a provider for `Blog` is `Acme\Blog\Providers`, and the Blade component namespace it registers is `Acme\Blog\View\Components`. Keep the generator paths of `config('modules.paths.generator')`.
  - `commandClassesIn('app/Console')` builds `Acme\Blog\Console\<File>` names.
  - `getSeederName('Blog')` is `Acme\Blog\Database\Seeders\BlogDatabaseSeeder`, and the `--dev` seeder class uses the same root.
  - `DynamicContentsService::getModuleModelClass` maps across `App`, a module with root `Acme\Blog` and a module with root `Modules\Shop`, every combination.
  - `models()` and `controllers()` key each class by the module name from the repository, not by `basename()` of its path, and build the class from `rootOf()`. Test with a module whose directory is `laracore` and whose name is `Core`.
  - `CoreDatabaseSeeder::moduleForModel('Acme\Blog\Models\Post')` is `Blog`, and an `App\` model gives `Core`.
  - `FeatureModuleGate` finds the module of a model through `class_module()`, with no regular expression on `Modules`.
- [x] **Step 2: Run them.** Expected: FAIL.
- [x] **Step 3: Move each site onto the resolver.** The `PathNamespace` trait may stay for its path helpers only. `Entity` keeps deriving the preset class from its own class name; only a site that builds a namespace from a root changes.
- [x] **Step 4: Run** the new tests, then `vendor/bin/pest Modules/Core/tests Modules/AI/tests`, and `php artisan module:seed Core --help` as a smoke check. Expected: PASS.
- [x] **Step 5: Commit** in `Modules/Core` and `Modules/AI`: `refactor(core): derive module classes through the namespace resolver`.

### Task 4: Tooling sites, Swagger tags and the architecture gate

**Files:**
- Modify: `Modules/Core/app/Console/SwaggerGenerateCommand.php`, `Modules/Core/app/Overrides/ModuleDocGenerator.php`, `Modules/Core/app/Filament/Utils/AttributeLabelResolver.php`, `Modules/Core/app/Filament/Utils/HasTranslatedResourceLabels.php`, `Modules/Core/app/Filament/FilamentTraitResolver.php`, `Modules/Core/app/Services/Docs/ModuleInfoService.php`, `Modules/Core/app/Locking/Console/LockedAddCommand.php`, `Modules/Core/app/Console/TranslationMakeCommand.php`, `Modules/Core/app/Console/MakeModelTranslatableCommand.php`, `Modules/Core/app/Console/ModelMakeCommand.php`, `Modules/Core/app/Console/DeclareModelColumnsCommand.php`, `Modules/Core/app/Console/MakeFilamentResourcesCommand.php`, `Modules/Core/app/Console/CreateEntityCommand.php`, and any other file the gate reports
- Create: `Modules/Core/tests/Unit/Architecture/ModuleNamespaceLiteralsTest.php`

**Interfaces:**
- Consumes: `IModuleNamespaceResolver`.
- Produces: `ModuleDocGenerator` takes the module name as its own constructor argument and uses it for the tags, so the tags no longer come from a namespace.

- [x] **Step 1: Write the gate,** in the style of `DatabaseConnectionAffinityTest`: parse with `nikic/php-parser`, collect `String_` and `InterpolatedString` nodes. A function `module_namespace_literals(string $source): list<string>` returns the literal values that build or match a module namespace. A table-driven test pins it:

  | Literal | Flagged |
  |---|---|
  | `'Modules\\'` | yes |
  | `'Modules\\Core'` | yes |
  | `'Laraplate\\CMS\\Models\\'` | yes |
  | `"Modules\\{$module}\\Models\\Entity"` | yes |
  | `'/^Modules\\\\([^\\\\]+)\\\\/'` | yes |
  | `'Run a bulk import <fg=cyan>(📰 Modules\\CMS)</fg=cyan>'` | no, text with spaces |
  | `'use Modules\\Core\\SoftDeletes\\SoftDeletes;'` | no, generated code |
  | `Content::class` | no |

  Rule: flag a literal whose value has no whitespace and starts with `Modules\` or `Laraplate\`, or whose value contains `Modules\\` or `Laraplate\\`, the escaped form a regular expression uses. A second test scans `Modules/*/app`, `database`, `routes` and `config` and expects an empty list. It excludes the resolver, `LegacyModuleNamespace` of Task 5 and files carrying the marker `rename-module-namespace: skip-file`. A third test expects no call to `config('modules.namespace')` outside the resolver.
- [x] **Step 2: Run it.** `vendor/bin/pest Modules/Core/tests/Unit/Architecture/ModuleNamespaceLiteralsTest.php`. Expected: the table passes; the scan fails and lists the remaining sites.
- [x] **Step 3: Move every listed site onto the resolver.** `SwaggerGenerateCommand` passes the module name to `ModuleDocGenerator`, and stops building `<configured root>\<name>`.
- [x] **Step 4: Run** the gate, `Modules/Core/tests/Feature/NamespaceRename/SwaggerDocumentsStayStableTest.php`, and `vendor/bin/pest Modules/Core/tests Modules/AI/tests`. Expected: PASS. The Swagger snapshot proves the tags and operation ids did not move.
- [x] **Step 5: Commit** in `Modules/Core`: `refactor(core): one resolver for every module namespace, guarded by an architecture test`.

### Task 5: Old names: the legacy namespace and the fallback autoloader

**Files:**
- Create: `Modules/Core/app/Support/LegacyModuleNamespace.php`, `Modules/Core/app/Support/LegacyClassAutoloader.php`
- Modify: `Modules/Core/app/Providers/CoreServiceProvider.php`
- Test: `Modules/Core/tests/Unit/Support/LegacyModuleNamespaceTest.php`, `Modules/Core/tests/Unit/Support/LegacyClassAutoloaderTest.php`, with test classes under `Modules/Core/tests/Stubs/LegacyNamespace/`

**Interfaces:**
- Consumes: `IModuleNamespaceResolver`.
- Produces `LegacyModuleNamespace`, `final`, constructed with the resolver:
  - `public const array NAMES = ['Core', 'CMS', 'AI', 'ERP', 'MES', 'SAO', 'Shop', 'CRM'];`
  - `appliesTo(string $module): bool`: true when `$module` is in `NAMES` and `rootOf($module)` does not start with `Modules\`, which means the installed module of that name is Laraplate's;
  - `forward(string $value): string`: rewrites `Modules\<Name>\` to `Laraplate\<Name>\` for every name it applies to, in the single and in the doubled backslash form, with a boundary after the name;
  - `backward(string $value): string`: the inverse.

  It builds `Modules\` and `Laraplate\` from parts, so the rename script of Task 8 finds no literal to rewrite in it.
- Produces `LegacyClassAutoloader`, `final`, constructed with `LegacyModuleNamespace`: `register(): void`, appended with `spl_autoload_register`, and `load(string $class): void`, which aliases the old name to `forward($class)` with `class_alias` when the new class, interface, trait or enum exists. Registered in `CoreServiceProvider::register()`.

- [x] **Step 1: Write the failing tests.** Test files carry the marker comment `// rename-module-namespace: skip-file`. Use a resolver fake where `Core` has root `Laraplate\Core` and `Shop` has root `Modules\Shop`, the second case being an application module named like a Laraplate one.
  - `forward('Modules\Core\Models\User')` is `Laraplate\Core\Models\User`.
  - `forward('{"t":"Modules\\\\Core\\\\Models\\\\User"}')` rewrites the doubled form.
  - `forward('Modules\Shop\Models\Order')`, `forward('Modules\CoreExtra\X')`, `forward('Modules\Blog\Models\Post')` and `forward('App\Models\User')` are unchanged.
  - `backward(forward($x)) === $x` for every input above.
  - With a stub class declared under `Laraplate\Core\...` in `tests/Stubs/LegacyNamespace/`, `class_exists('Modules\Core\...')` is true after `register()`, and the two names are the same class.
  - `unserialize(serialize-like string naming the old class)` returns an instance of the new class: build the string with `serialize()` of the new class, then put the old name in it, adjusting the length prefix.
  - No alias is made for `Modules\Shop\...`.
- [x] **Step 2: Run them.** Expected: FAIL.
- [x] **Step 3: Implement** both classes and the registration.
- [x] **Step 4: Run** the two tests and `vendor/bin/pest Modules/Core/tests`. Expected: PASS.
- [x] **Step 5: Commit** in `Modules/Core`: `feat(core): load old module class names through a guarded fallback autoloader`.

### Task 6: Stored class names: audit, rewriter and data migrations

**Files:**
- Create: `Modules/Core/app/Database/StoredClassNameRewriter.php`
- Create: `Modules/Core/database/migrations/<date>_000000_rename_stored_module_class_names.php`, `Modules/CMS/database/migrations/<date>_000000_rename_stored_module_class_names.php`, `Modules/ERP/database/migrations/<date>_000000_rename_stored_module_class_names.php`. `<date>` is the day the task runs, later than every existing migration.
- Test: `Modules/Core/tests/Integration/Database/StoredClassNameRewriterTest.php`, `Modules/Core/tests/Integration/Database/RenameStoredModuleClassNamesMigrationTest.php`, and one migration test each in CMS and ERP
- Modify: this plan, section "Audit results"

**Interfaces:**
- Consumes: `LegacyModuleNamespace` from Task 5.
- Produces `StoredClassNameRewriter`, `final`, constructed with `LegacyModuleNamespace`:
  - `forward(ConnectionInterface $connection, string $table, string $column): int`;
  - `backward(ConnectionInterface $connection, string $table, string $column): int`.

  Each returns the number of rows changed, and returns 0 when the table or the column does not exist. It selects the distinct values of the column that contain `Modules` or `Laraplate`, without a backslash in the filter so the query is portable to DB2, computes the new value in PHP, and updates `where column = old value`. This also works on pivot tables that have no `id`.

- [x] **Step 1: Audit.** On the branch as it is, run `php artisan migrate:fresh --seed` and then `php artisan db:seed --dev --micro`. Scan every string, text and JSON column of every table for values containing `Modules\`, and record each table and column with an example value under "Audit results" below. Also check the classified list in `Modules/Core/tests/Unit/Architecture/PolymorphicColumnsAreClassifiedTest.php`, the permission pivots `vend_model_has_roles.model_type` and `vend_model_has_permissions.model_type`, `notifications.type`, Scout index names, cache keys, Livewire component names and translation namespaces, and record which of them derive from a class name. A JSON column in the results adds a step to Step 3: a `forwardJson` and `backwardJson` pair that rewrites row by row by primary key.
- [x] **Step 2: Write the failing tests.** Test files carry the skip-file marker.
  - Rewriter, on sqlite, with a resolver fake as in Task 5: values `Modules\Core\Models\User`, `Modules\Shop\Models\Order` (application module), `Modules\Blog\Models\Post`, `App\Models\User` and the label `purchase-order`. After `forward`, only the first changed. A second `forward` returns 0. `backward` restores the original rows. A missing table returns 0. Mark the test `->group('db2')` too, so the DB2 workflow runs it.
  - Core migration: seed old names into every Core-owned column from the audit, then run `up()`: new names, and the application values unchanged. Run `up()` again: no change. `down()`: old names back.
  - CMS migration: `cms_taggables.taggable_type`. ERP migration: `erp_journal_entries.reference_type`, `erp_stock_movements.source_type`, `erp_stock_reservations.source_type`. Same three assertions each.
- [x] **Step 3: Implement** the rewriter and the three migrations. The Core migration covers the Core and host tables of the audit: the `core_` and `vend_` morph columns, `notifications.notifiable_type`, `notifications.type` and `personal_access_tokens.tokenable_type`. Each module migration names its tables through its `*Tables` enum. The connection comes from `app('db')->connection()`, as `deduplicate_approval_votes` does.
- [x] **Step 4: Run** the four test files, then `vendor/bin/pest Modules/Core/tests Modules/CMS/tests Modules/ERP/tests`. Expected: PASS.
- [x] **Step 5: Commit** in `Modules/Core`, `Modules/CMS` and `Modules/ERP`: `feat(core): rewrite stored module class names on upgrade`, and in `laraplate` the plan with the audit results.

**Audit results** (2026-12-19, branch `laraplate-as-package`, code still under `Modules\`):

Method. Database: sqlite file (the host `.env` points at a pgsql server that is not running), with `DB_CONNECTION=sqlite DB_DATABASE=<scratch>/audit.sqlite CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync SCOUT_DRIVER=collection SCOUT_QUEUE=false` (the redis cache of `.env` has no server either; `create_permission_tables` flushes the cache). `php artisan migrate:fresh --seed --force` passed. `php artisan db:seed --dev --micro --force` seeded the Core dev data (56 users) and then failed in the CMS dev seeder, every time and with `--resume` too: `UNIQUE constraint failed: cms_tags_translations.locale, cms_tags_translations.slug` in all three parallel batches. Running the CRM, ERP, MES and SAO dev seeders on their own with `--class` fails the same way, because each reseeds the CMS tags first. So the scan covers the base seed of every module plus the Core dev data; the tables the dev seed would fill are covered by the static review below. Scan: every `char`, `varchar`, `text`, `json` and untyped column of every table, for values matching `%Modules\%` and `%Laraplate\%`. Static review: every `*_type`, `type`, `model`, `class`, `node`, `command`, `entity`, `payload` column of every migration, the classified list in `PolymorphicColumnsAreClassifiedTest.php`, and the code that writes each candidate.

Stored class names, rewritten:

| Table | Column | Owner | Example value | Rewritten by |
|---|---|---|---|---|
| `core_versions` | `versionable_type` | Core | `Modules\CMS\Models\Entity` (185 rows, 17 values) | Core migration, `forward` |
| `core_versions_sets` | `root_type` | Core | `Modules\CMS\Models\Entity` (185 rows) | Core migration, `forward` |
| `core_versions_epochs` | `root_type` | Core | `Modules\Core\Models\ACL` (17 rows) | Core migration, `forward` |
| `core_seed_runs` | `node` | Core | `Modules\AI\Database\Seeders\AIDatabaseSeeder` (11 rows); read by `db:seed --resume` | Core migration, `forward` |
| `core_acls` | `filters` (JSON) | Core | `{"filters":[{"relation":"model","morph_types":["Modules\\CMS\\Models\\Content"],...}]}`, the CMS anonymous-reader ACL | Core migration, `forwardJson` |
| `core_versions` | `contents` (JSON) | Core | the version of the ACL row above, seeded on every install; its `filters` attribute is a JSON string inside JSON, so the names have quadruple backslashes, which `LegacyModuleNamespace` rewrites since fix round 1; a versioned `*_type` attribute has the doubled form | Core migration, `forwardJson` |
| `core_versions` | `original_contents` (JSON) | Core | none seeded; same shape as `contents` | Core migration, `forwardJson` |
| `core_model_embeddings` | `model_type` | Core | none seeded; morph, `getMorphClass()` | Core migration, `forward` |
| `core_record_origins` | `referable_type` | Core | none seeded; morph | Core migration, `forward` |
| `core_outbox_events` | `aggregate_type` | Core | none seeded; `OutboxRecorder` writes `$owner->getMorphClass()` | Core migration, `forward` |
| `core_modifications` | `modifiable_type`, `modifier_type` | Core | none seeded; morph | Core migration, `forward` |
| `core_approvals` | `approver_type` | Core | none seeded; `HasApprovals` writes `$user::class` | Core migration, `forward` |
| `core_disapprovals` | `disapprover_type` | Core | none seeded; morph | Core migration, `forward` |
| `vend_media` | `model_type` | Core | none seeded; morph | Core migration, `forward` |
| `vend_model_has_roles` | `model_type` | Core (permission pivot) | `App\Models\User` (5 rows): the host user class, left as it is; a `Modules\Core\Models\User` row is rewritten | Core migration, `forward` |
| `vend_model_has_permissions` | `model_type` | Core (permission pivot) | none seeded | Core migration, `forward` |
| `notifications` | `notifiable_type`, `type` | host table, Core migration | none seeded; notifiable morph and notification class | Core migration, `forward`, skipped when the table is missing |
| `personal_access_tokens` | `tokenable_type` | host table | none seeded; morph | Core migration, `forward`, skipped when the table is missing |
| `cms_taggables` | `taggable_type` | CMS | none seeded (the tag dev seed failed); morph, `HasTags` | CMS migration, `forward` |
| `erp_journal_entries` | `reference_type` | ERP | none seeded; `JournalPostingService` writes `getMorphClass()`, `FxRevaluationService` the label `fx_revaluation` | ERP migration, `forward` (labels untouched) |
| `erp_stock_movements` | `source_type` | ERP | none seeded; `DeliveryNoteLine` morph class or an opaque label | ERP migration, `forward` |
| `erp_stock_reservations` | `source_type` | ERP | none seeded; opaque `(source_type, source_id)` pair, a morph class or a label | ERP migration, `forward` |

No AI, MES, SAO, Shop or CRM column stores a class name, so those modules get no migration.

Not rewritten:

| Table or site | Column | Why |
|---|---|---|
| `jobs`, `failed_jobs` | `payload` | serialized command inside JSON: left to the legacy alias (Task 5) |
| `cache` | `value` | serialized: left to the alias |
| `sessions` | `payload` | serialized: left to the alias |
| `job_batches` | `options` | serialized: left to the alias |
| `core_outbox_events` | `event_type` | a label such as `erp.invoice.posted`, not a class |
| `core_search_query_stats` | `model` | the searched table name (`$model->getTable()`), not a class |
| `core_cron_jobs` | `command` | Artisan signatures (`auth:clear-licenses`) |
| `core_settings` | `action_command`, `value` | Artisan signatures; no class name in the 417 seeded rows |
| `core_entities`, `core_fields` | `type` | enum values (`contents`, `categories`) |
| `core_versions_epochs` | `definition`, `fingerprint` | columns, translation columns and relation keys of the root: no class name, so the fingerprint does not change with the root |
| `core_presettables` | `fields_snapshot` | field definitions, no class name |
| `core_modifications` | `modifications` | the attribute changes an approval waits on; no approvable model has a class-name attribute today, so no class name is stored |
| `notifications` | `data` | Filament payload (title, body, icon, view names); empty in the audit, no class name written by the module notifications |
| `ai_write_proposals` | `entity`, `payload` | entity and module names of the CRUD tools |
| Scout index names | | `searchableAs()` defaults to the table name |
| Cache keys | | `HasCache::getCacheKey()` is the table name; `CacheManager::key()` takes explicit parts |
| Livewire component names | | derived from the class at runtime, never stored; only browser snapshots of pages open across the deploy hold them |
| Translation namespaces | | default namespace, file name per module (`core.php`), no class |

### Task 7: The rename script

**Files:**
- Create: `scripts/rename-module-namespace.php` in `laraplate`
- Test: `tests/Unit/RenameModuleNamespaceScriptTest.php`

**Interfaces:**
- Produces: `php scripts/rename-module-namespace.php [--dry-run] <directory>...`. It prints `<files> files changed, <replacements> replacements` and exits 0.
- Rules:
  - pattern `/Modules(\\\\+)(Core|CMS|AI|ERP|MES|SAO|Shop|CRM)(?![A-Za-z0-9_])/`, replaced by `Laraplate$1$2`;
  - extensions `php`, `json`, `neon`, `md`, `mdc`;
  - skipped directories `vendor`, `node_modules`, `.git`, `storage`, `bootstrap/cache`;
  - skipped files: `composer.lock`, every `CHANGELOG.md`, Markdown under `docs/superpowers/`, `docs/plans/`, `.cursor/plans/` and `.kiro/specs/`, and any file containing `rename-module-namespace: skip-file`.

- [x] **Step 1: Write the failing test.** It builds a temporary tree and runs the script with `exec(PHP_BINARY . ' scripts/rename-module-namespace.php ' . $dir)`.
  - `use Modules\Core\Models\User;` in a `.php` file becomes `use Laraplate\Core\Models\User;`.
  - `"Modules\\CMS\\": "app/"` in a `.json` file becomes `"Laraplate\\CMS\\": "app/"`.
  - These stay as they are: `Modules\Blog\X`, `Modules\CoreExtra\X`, the path `Modules/Core/app`, `'namespace' => 'Modules'`, a file in `vendor/`, `composer.lock`, `docs/superpowers/plans/x.md`, `CHANGELOG.md`, and a file carrying the marker.
  - `--dry-run` reports the same counts and writes nothing.
  - A second run reports `0 files changed, 0 replacements`.
- [x] **Step 2: Run it.** `vendor/bin/pest tests/Unit/RenameModuleNamespaceScriptTest.php`. Expected: FAIL, the script does not exist.
- [x] **Step 3: Implement** the script, in plain PHP with no dependency.
- [x] **Step 4: Run** the test. Expected: PASS.
- [x] **Step 5: Commit** in `laraplate`: `chore: script for the Laraplate namespace rename`.

### Task 8: The rename

**Files:**
- Modify: every living file of `laraplate` and of the eight modules that names `Modules\<Name>`, including each module's `composer.json` and `module.json`, `phpstan.neon`, `phpstan-baseline.neon` and `tests/.pest/shards.json`
- Create: `tests/Unit/NoLegacyModuleNamespaceTest.php` in `laraplate`, `Modules/Core/tests/Feature/NamespaceRename/LaraplateModulesResolveToLaraplateTest.php`, `Modules/Core/tests/Feature/NamespaceRename/PolymorphicRelationsAfterUpgradeTest.php`

**Interfaces:**
- Consumes: the script of Task 7, the snapshots of Task 1, and the migrations of Task 6.

- [x] **Step 1: Write the failing tests.**
  - `NoLegacyModuleNamespaceTest` scans the living files of the host and of `Modules/*`, by the same rules as the script, and expects no match of the script's pattern. It skips files with the marker.
  - `LaraplateModulesResolveToLaraplateTest`: for every module flagged `laraplate_owned`, `rootOf($name)` is `Laraplate\<Name>`, and `class_module()` of one of its models is `<Name>`.
  - `PolymorphicRelationsAfterUpgradeTest`: insert raw rows with old names into `vend_media.model_type` and `cms_taggables.taggable_type` for a seeded content, run the three data migrations, and assert that `$content->media` and `$content->tags` load them. It carries the marker.
- [x] **Step 2: Run them.** Expected: FAIL, old names everywhere and no `Laraplate\` class.
- [x] **Step 3: Run the script.** First `php scripts/rename-module-namespace.php --dry-run . Modules/*`, and keep the counts in the commit message. Then the same command without `--dry-run`.
- [x] **Step 4: Rebuild.** Run `composer dump-autoload` and `php artisan optimize:clear`, then clear the module cache.
- [x] **Step 5: Run everything.**
  - The three new tests and `Modules/Core/tests/Feature/NamespaceRename`, which holds the Task 1 snapshots of tables and Swagger documents.
  - Then `php artisan test --compact`, `composer test:types`, `composer test:type-coverage` and `vendor/bin/pint --dirty --format agent`.

  Expected: all green, the snapshots unchanged, and no new PHPStan error. A baseline entry that no longer matches is a defect to fix, not to regenerate.
- [x] **Step 6: Commit.** In each module repository: `refactor!: move the module namespace to Laraplate\<Name>`. In `laraplate`: the host files and the new tests, with the module pointers bumped.

### Task 9: The importers

**Files:**
- Modify: every living file of `laraplate-importers` that names `Modules\<Name>`, its test stubs under `tests/Stubs/` included

- [x] **Step 1: Write the failing check.** Run the script with `--dry-run` on `laraplate-importers`. Expected: a non-zero count, today 133 references in 48 files of `src` and `tests`, the stubs included.
- [x] **Step 2: Run the script** on `laraplate-importers` without `--dry-run`, then `composer dump-autoload` there.
- [x] **Step 3: Run its suite,** `composer test` (`pest --compact`) in `laraplate-importers`, and a dry run of one importer against the host on the branch. Expected: green. A second dry run of the script reports 0 replacements.
- [x] **Step 4: Commit** in `laraplate-importers`: `refactor!: follow the Laraplate namespace`. The dependency stays one-way, importer to Laraplate.

### Task 10: Documentation and closing

**Files:**
- Create: `Modules/Core/docs/rag/MODULE_NAMESPACES_DEVELOPER.md`, `Modules/Core/docs/UPGRADING_TO_LARAPLATE_NAMESPACE.md`
- Modify: `Modules/Core/docs/rag/MODULE.md`, `Modules/Core/README.md`, `docs/superpowers/plans/INDEX.md`, this plan

- [x] **Step 1: Developer documentation,** `MODULE_NAMESPACES_DEVELOPER.md`:
  - the two roots, `Laraplate\*` for Laraplate and `App\*` and `Modules\*` for the application author;
  - the resolver and its four methods, and the rule that no code builds a module namespace from a string, with the architecture gate that enforces it;
  - the fallback autoloader, what it covers and that it goes in a later major version;
  - the skip-file marker and why it exists.
- [x] **Step 2: Upgrade guide,** `UPGRADING_TO_LARAPLATE_NAMESPACE.md`, the eight steps and the rollback of the spec section "Upgrading an existing installation". Add the columns the audit found, the flush of the application cache, and the note that a rollback after traffic has resumed loses jobs queued by the new code unless the queues are drained first. Link it from `MODULE.md` and from the Core README.
- [x] **Step 3: Verify the documentation.** Run `vendor/bin/pest tests/Unit/NoLegacyModuleNamespaceTest.php`. Expected: PASS. The upgrade guide names old classes and carries the marker.
- [x] **Step 4: Close the plan.** Add the `INDEX.md` line. Tick every box, set `status: completed`, and add `## Delivery status (<date>)` with `**Documented in:** Modules/Core/docs/rag/MODULE_NAMESPACES_DEVELOPER.md, Modules/Core/docs/UPGRADING_TO_LARAPLATE_NAMESPACE.md`. No release: the branches stay open for phase 3, and the major release follows the whole work. Run `vendor/bin/pest tests/Unit/ClosedPlansPointToDocumentationTest.php`. Expected: PASS.
- [x] **Step 5: Commit** in `Modules/Core` and `laraplate`: `docs(core): module namespaces and the upgrade guide`.

## Delivery status (2026-12-19): shipped on branch `laraplate-as-package`, not merged or released

The eight modules live under `Laraplate\<Name>` in `laraplate`, its eight module repositories and `laraplate-importers`, each on `laraplate-as-package`. Nothing is merged and nothing is released: the major release follows the whole "Laraplate as a package" work, after the maintainer confirms it.

**Documented in:** `Modules/Core/docs/rag/MODULE_NAMESPACES_DEVELOPER.md`, `Modules/Core/docs/UPGRADING_TO_LARAPLATE_NAMESPACE.md`.

Divergences from this plan:

- The resolver reads each module's root from the PSR-4 key of its `composer.json`, not from a `laraplate_owned` flag. An application module named like a Laraplate one keeps its own root.
- Stored names are rewritten in the 1, 2 and 4 backslash forms. PHP-serialized values are never rewritten in the database: they rely on the fallback autoloader.
- The three data migrations are named `2026_12_19_100000_rename_stored_{core,cms,erp}_class_names.php`, so databases that ran an earlier no-op version run them again. The rewrite is idempotent.
- The rename script also rewrites `.stub` files, skips `tests/.pest` (Pest derives `shards.json` keys from file paths, which stay under `Modules/`), and has a `--list` option. `tests/.pest/shards.json` was not renamed, although Task 8 listed it.
- `PolymorphicRelationsAfterUpgradeTest` lives in `Modules/CMS/tests/Integration/Migrations/`, not in Core, because Core stays generic. It runs the Core and CMS migrations only.
- The architecture gate also scans the host's `app`, `database`, `config` and `routes`. It found `DevDatabaseSeeder`, which now resolves seeder classes through the resolver.
- Not in the plan: Core binds its own `CallQueuedHandler`, which rewrites old class names inside a queued command, with every length prefix recomputed, before it is unserialized. A class alias alone loses private properties, because PHP keys them by the declaring class. Later links of a `Bus::chain` and the `retryUntil()` read of `queue:retry` are not covered and are documented.
- The legacy loader and the resolver are registered before Core checks the application user model, so a user model that extends, implements or uses an old-named Core class boots. Old activator class names in `config/modules.php` still stop the boot: the upgrade guide makes updating them a required step, and a loader that needs no container is left to phase 3.
- The base `ModuleServiceProvider` binds the resolver with `singletonIf`, so an application module that registers before Core boots.
- The upgrade guide runs the rollback as `down()` on the new code, then the old code. The spec's order cannot work, because the old code has neither the migrations nor the rewriter.
- The Swagger and model-table snapshot tests of Task 1 and their fixtures were removed on 2026-12-21, with the maintainer's approval, once Task 8 had used them. They failed on any new model or route and when Core ran without the other modules. `LaraplateModulesResolveToLaraplateTest` stays.
- Follow-up of 2026-12-20, approved by the maintainer: the deferred minor findings were fixed on the same branch. `ApprovalNotificationService` now finds models with approvals in the enabled modules of the module repository, through the resolver, instead of every folder under `Modules/`: disabled modules get no approval reminders (`Modules/Core/docs/rag/NOTIFICATIONS.md`). Seven of its tests that exercised the removed private scan by reflection or by mocking `File` on `base_path('Modules')` were replaced by three behaviour tests.
