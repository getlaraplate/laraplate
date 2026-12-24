---
status: completed
module: core, cms, ai, erp, mes, sao, shop, crm
---
# Laraplate as a package, phase 3: bootstrap package. Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Goal:** Any Laravel 13 application can `composer require getlaraplate/laracore`, run `php artisan laraplate:install`, and get a working Laraplate with the chosen modules living in `vendor/getlaraplate/`, while the development host keeps its submodule layout and its own suite.

**Architecture:** First the facts nobody has checked yet: why four framework providers are registered early. Then the packages become honest Composer citizens: type `library`, every used dependency declared, inter-module requirements, drivers in `suggest`, and the host `replace`s the eight packages. Then every site that assumes `Modules/` or a directory name moves onto the module repository, behind a static vendor-layout fixture module whose directory name differs from its module name. The skeleton's logic moves into Core providers and the panel moves into Core behind a flag. Last, a small auto-discovered bootstrap provider carries `laraplate:install`, and a CI job builds a fresh application with the modules copied into `vendor/`.

**Tech Stack:** PHP 8.5, Laravel 13, Pest 5, Filament 5, `nwidart/laravel-modules` 13.6.1, `coolsam/modules` 5.4.0, Laravel Prompts 0.3, Symfony Process, `composer/semver` and `nikic/php-parser` (both already installed). Repositories: `laraplate`, `laracore`, `laracms`, `laraai`, `laraerp`, `larames`, `larasao`, `larashop`, `laracrm`.

**Spec:** `../docs/superpowers/specs/2026-12-19-laraplate-as-package-design.md` at the stack root: decisions 3 ("Package layout"), 4 ("The `composer.json` files"), 5 ("What leaves the skeleton"), 6 ("The `laraplate:install` command"), 9 ("Testing"), the phasing item 3, "To verify early" and "Releases".

## Global Constraints

- Branch `laraplate-as-package` in every repository this plan touches, the same name everywhere. Never commit on a default branch. Nothing is merged and nothing is released at the end of this plan: one major release follows the whole work, after the maintainer confirms it (spec, "Releases").
- PHP >= 8.5 and Laravel ^13. Core also needs `ext-pcntl`, `ext-posix`, `ext-redis`, `ext-sockets` and `ext-intl`.
- Dependencies stay permissive. No new dependency: `composer/semver`, `nikic/php-parser`, `symfony/process` and `laravel/prompts` are already installed.
- A package cannot edit `bootstrap/app.php`. Whatever the skeleton does there must be done from a service provider, or be left to the install command.
- Anti-goal: a skeleton that still carries logic. Whatever the application skeleton does today to run Laraplate must live in a package.
- Anti-goal: silent edits of an existing application. The install command never rewrites a user file without showing the change and asking.
- The install command never overwrites an existing configuration file. Where the application's file differs, it prints the keys Laraplate needs.
- Neither Core nor the install command touches the application's routes.
- The scan path is `vendor/getlaraplate/*`, never `vendor/*/*`.
- A module's name comes from its `module.json`, never from its directory.
- `username` comes from `name`, never from the email, because the username is public.
- Laraplate stays generic: Core learns nothing about a specific module beyond the list of the eight names it already holds.
- Versions, changelogs and tags come only from `scripts/version.sh`. No `version` field is edited by hand.
- Nothing about the licence permission lands in this plan: phase 1 owns it and it waits for the legal review.
- Every PHP file: `declare(strict_types=1);`, explicit types, braces, `#[Override]` on overrides, `final` and `readonly` where the surrounding code uses them. Type coverage stays at 100%: `composer test:type-coverage`.
- Tests first. Narrow runs from `laraplate/`: `vendor/bin/pest <path>`. Before each commit: `vendor/bin/pint --dirty --format agent`. Never commit `composer.lock` or `.env`.
- The host runs with every module checked out under `Modules/*` on the branch `laraplate-as-package`, and with `composer install` done.

## Review Focus

1. An application module, `Modules\Blog` with a `BlogPlugin` and its own commands, installed beside the vendor modules. Expected: its plugin still reaches the panel once the Coolsam glob is off, and the write guard still lets generators write into `Modules/Blog`. Pinned in Tasks 5 and 6.
2. The flip of the configuration merge silently changes a value the host relies on, because a Core scalar used to win. Expected: every key the host file sets keeps the host value, and every disagreement found today is listed and settled in the task. Pinned in Task 7.
3. `laraplate:install` run a second time, or after a crash between `composer require` and the migration. Expected: no file rewritten, no prompt for something already done, `modules_statuses.json` keeps the application's own entries. Pinned in Tasks 15 and 16.
4. A `users` table where two rows slug to the same name, one soft-deleted, one with `name` holding an email, one with `name` null, and a run interrupted after the column was added. Expected: unique names by ascending `id`, `user-{id}` for the last two, a rerun that completes. Pinned in Task 11.
5. `composer require` of a single module, `getlaraplate/larames`, in a consumer. Expected: ERP, CRM and Core come with it and the install command enables all four. Pinned in Tasks 2 and 14.

---

### Task 1: Early-provider spike

The spec's open item. Answer it before anything moves out of `bootstrap/app.php`.

**Files:**
- Modify: `bootstrap/app.php` (only if the outcome is A or B)
- Create: `Modules/Core/tests/Feature/Bootstrap/EarlyProvidersTest.php`
- Modify: this plan (record the outcome under the task)

**Interfaces:**
- Produces: one outcome, recorded here as `Outcome: A`, `B` or `C`, which Tasks 8 and 15 read.
  - A: the hook is not needed. It is removed.
  - B: needed, and `LaraplateBootstrapServiceProvider::register()` (Task 12) registering the four providers gives the same ordering.
  - C: needed, and no provider can give it. The install command offers the `bootstrap/app.php` patch (Task 15).

- [x] **Step 1: Reproduce without the hook.** Comment out the `beforeBootstrapping(RegisterProviders::class, ...)` block. Run, each with `MODULES_ACTIVATOR=multi` and then `database`, and with a cold `bootstrap/cache`: `php artisan list`, `php artisan module:list`, `php artisan horizon:list`, `vendor/bin/pest Modules/Core/tests --stop-on-failure`. Record each failure with its stack trace.
- [x] **Step 2: Find the first caller.** For each failure, name the first class that resolves `redis`, `cache`, `files` or `translator` before `RegisterProviders` reaches it. The suspect is `ModuleDatabaseActivator`. Write the finding and the outcome letter under this task.
- [x] **Step 3: Write `it registers the early framework providers before the module repository`.** It asserts that the keys of `app()->getLoadedProviders()` list `RedisServiceProvider`, `CacheServiceProvider`, `FilesystemServiceProvider` and `TranslationServiceProvider` before `Nwidart\Modules\LaravelModulesServiceProvider`. Outcome A: replace it by `it boots the module repository with a cold cache` running `module:list` through `Artisan::call` with `bootstrap/cache/modules.php` absent.
- [x] **Step 4: Apply the outcome.** A: delete the block. B: leave the block until Task 12 moves it, and note that here. C: leave the block; Task 15 owns the patch.
- [x] **Step 5: Run** `vendor/bin/pest Modules/Core/tests/Feature/Bootstrap/EarlyProvidersTest.php`. Expected: PASS.
- [x] **Step 6: Commit** in Core and the host: `test(core): pin the early framework provider order` and `chore: record the early-provider spike`.

**Finding (2026-12-21).** The hook is needed. `ProviderRepository::load()` registers every eager provider first and calls `addDeferredServices()` only afterwards, so during registration the deferred `cache`, `redis` and `translator` bindings do not exist yet. `Nwidart\Modules\LaravelModulesServiceProvider::register()` calls `registerModules()`, which resolves `ModuleManifest`, which resolves the `ActivatorInterface` singleton. The first caller is `Laraplate\Core\Helpers\ModuleDatabaseActivator`: its constructor reads the module statuses through `Cache::store()->remember()` (`getModulesStatuses()`), and `ModuleMultiActivator` reaches the same cache through `ModuleDatabaseActivator::checkModulesTable()` (`Cache::get()`) as soon as the manifest asks for a status.

Without the hook, cold `bootstrap/cache`:
- `MODULES_ACTIVATOR=database`: `artisan list`, `module:list`, `horizon:list` and every Core test (5880 of 5880 in the run) fail with `Target class [cache] does not exist`, from `ModuleDatabaseActivator::__construct()`.
- `MODULES_ACTIVATOR=multi`: everything boots, but `checkModulesTable()` swallows the same exception (it logs `Error checking modules db activator: Target class [cache] does not exist.`) and falls back to the file activator, so the modules table is ignored. A module disabled in `core_modules` is listed `[Enabled]` by `module:list`. The Core suite does not catch this: the same 55 tests fail with and without the hook (Memcached, Db2 and the other baseline failures).
- `redis` is the second need: with `CACHE_STORE=redis` and only the cache provider registered early, `cache` resolves `redis` to the `\Redis` extension class (`RedisStore::__construct(): Argument #1 must be of type Factory, Redis given`). `FilesystemServiceProvider` is an eager `Illuminate\` provider and is registered before every package anyway; no `translator` resolution during registration was observed. All four stay early: two are required, two are harmless.

`horizon:list` fails with `RedisException: Connection refused` with and without the hook (no Redis server here); that failure is environmental.

**Outcome: B.** Composer writes `vendor/composer/installed.json` sorted by package name (`strcmp`), `PackageManifest` keeps that order, and `registerConfiguredProviders()` registers the `Illuminate\` providers, then the discovered packages, then `bootstrap/providers.php`. `nwidart/laravel-modules` is itself a discovered package, so a provider discovered from a `getlaraplate/*` package registers before it. Verified with the hook commented out and a temporary discovered provider placed at `getlaraplate/laracore` in a manifest built the way `PackageManifest` builds it: `module:list` reports the disabled module `[Disabled]` with both activators, the same as with the hook, and the cache provider stays ahead of Nwidart with a cold and a warm `services.php`. The temporary provider and manifest are gone; `bootstrap/app.php` is unchanged. The block stays in `bootstrap/app.php` until Task 12 moves it into `LaraplateBootstrapServiceProvider::register()`.

Constraints for Task 12: the bootstrap provider must live in a package whose name sorts before `nwidart/laravel-modules`, and it cannot be listed in `bootstrap/providers.php` (those register after every package). The development host installs no `getlaraplate/*` package in `vendor/`, so the provider is not discovered there: the host needs its own way to register it before Nwidart, or keeps the hook. `EarlyProvidersTest` pins the order either way.

### Task 2: Module manifests

**Files:**
- Modify: `Modules/{Core,AI,CMS,CRM,ERP,MES,SAO,Shop}/composer.json`
- Modify: `Modules/Core/app/Providers/CoreServiceProvider.php` (the `ReservedWords` and ide-helper guards)
- Modify: `Modules/SAO/tests/Unit/ModuleMetadataTest.php`, `Modules/MES/tests/Unit/ModuleDependencyTest.php`
- Create: `tests/Unit/ModuleManifestsAgreeTest.php`

**Interfaces:**
- Produces: in every module `composer.json`, `"type": "library"`, declared dependencies and `getlaraplate/*` requirements. In Core's, a `suggest` section with seven `getlaraplate/*` entries and the two drivers. Task 14 reads Core's `suggest`.

- [x] **Step 1: Write the failing tests** in `tests/Unit/ModuleManifestsAgreeTest.php`, each looping over `glob(base_path('Modules/*/module.json'))`:
  - `it gives every module the library type`: `type === 'library'`.
  - `it mirrors every module.json requirement as a composer requirement`: for each name in `module.json` `requires`, the module's `composer.json` `require` holds the package whose `module.json` `name` is that name.
  - `it constrains each module requirement to the version checked out beside it`: `Composer\Semver\Semver::satisfies(ltrim($required['version'], 'v'), $constraint)` is true.
  - `it lists every optional module in core suggest and nothing else`: the `getlaraplate/*` keys of Core's `suggest` equal the seven other package names; each value is a non-empty one-line string.
  - `it declares every vendor namespace a module imports`: for a fixed map of namespace prefixes to packages, `Nwidart\Modules\` to `nwidart/laravel-modules`, `Coolsam\Modules\` to `coolsam/modules`, `Filament\` to `filament/filament`, `Laravel\Sanctum\` to `laravel/sanctum`, `Laravel\Scout\` to `laravel/scout`, `Spatie\Permission\` to `spatie/laravel-permission`, `Livewire\` to `livewire/livewire`, `Symfony\Component\Yaml\` to `symfony/yaml`, `League\Csv\` to `league/csv`, `OpenSpout\` to `openspout/openspout`, a module whose `app/` has a `use` of the prefix requires the package. Packages already required by a module it requires count.
- [x] **Step 2: Run** `vendor/bin/pest tests/Unit/ModuleManifestsAgreeTest.php`. Expected: FAIL on type, requirements and suggest.
- [x] **Step 3: Edit the eight manifests.** Each gets `"type": "library"`. Requirements between modules, caret on the current major: Core `^2.0`, AI `^4.0`, ERP `^3.0`, CRM `^1.0`, CMS `^1.0`, SAO `^1.0`, Shop `^0.2`. AI, CMS, CRM and SAO require Core; ERP requires Core and CRM; MES requires ERP; Shop requires Core, CMS, ERP and SAO. Missing dependencies use the host's constraints: `coolsam/modules ^5.4`, `filament/filament ^5.6.3`, `laravel/sanctum ^4.3.2`, `nwidart/laravel-modules ^13.3`. For the others, read the constraint from the host `composer.json`, or from `composer.lock` with a caret on the installed minor.
- [x] **Step 4: Move the drivers.** Remove `yajra/laravel-oci8` and `easi-power/laravel-db2` from Core's `require`; add both to Core's `suggest`. Keep Core's `dont-discover`. Add both to the host's `require` at the same constraints, so the host keeps them. Guard `ReservedWords::contains` in `CoreServiceProvider` with `class_exists`, like the guards at lines 389-403. Guard the ide-helper registration with `class_exists(IdeHelperServiceProvider::class)`.
- [x] **Step 5: Fix the two module tests.** SAO `ModuleMetadataTest` asserts `type === 'library'`. MES `ModuleDependencyTest` re-enables its `getlaraplate/laraerp` assertion.
- [x] **Step 6: Run** `vendor/bin/pest tests/Unit/ModuleManifestsAgreeTest.php Modules/SAO/tests/Unit/ModuleMetadataTest.php Modules/MES/tests/Unit/ModuleDependencyTest.php`. Expected: PASS. Note for the final release: a major bump of a module needs the constraints of its dependents raised, and this test says so.
- [x] **Step 7: Commit** in each module: `build(<module>): declare dependencies and the library type`. In the host: `test: check that module manifests agree`.

### Task 3: Host composer and the installer

**Files:**
- Modify: `composer.json`, `README.md`
- Modify: README install sections of `Modules/{Core,AI,ERP,MES,SAO,Shop}`; `Modules/ERP/docs/rag/MODULE.md`, `Modules/ERP/docs/ERP_GUIDA_SEMPLICE.md`, `Modules/SAO/docs/rag/MODULE.md`
- Create: `tests/Unit/HostComposerManifestTest.php`

- [x] **Step 1: Write the failing test** `it replaces the eight module packages and drops the module installer`: the host `replace` has the eight `getlaraplate/*` names, each `*`; `joshbrw/laravel-module-installer` is absent from `require` and `config.allow-plugins`; `extra.installer-paths` is absent; `extra.merge-plugin.include` still holds `Modules/*/composer.json`.
- [x] **Step 2: Run it.** Expected: FAIL.
- [x] **Step 3: Edit the host `composer.json`** to satisfy it.
- [x] **Step 4: Prove the replace.** Run `composer update --dry-run --no-interaction 2>&1 | tee /tmp/claude-0/s/631140427623/scratchpad/composer-dry-run.txt`. Expected: no `getlaraplate/` install line and no conflict. A second copy in `vendor/` fails the task; in that case report the output before changing the approach.
- [x] **Step 5: Run** `composer validate --no-check-publish`, then `composer dump-autoload` and `vendor/bin/pest tests/Unit/HostComposerManifestTest.php`. Expected: valid, PASS.
- [x] **Step 6: Remove the installer from the docs.** Drop every `joshbrw` mention and every `composer require` instruction that relied on it. Leave the dated records as written.
- [x] **Step 7: Commit** in the host: `build: replace the module packages and drop the module installer`. In each module with a doc change: `docs(<module>): drop the module installer instructions`.

### Task 4: Vendor-layout fixture and the Laraplate sites

**Files:**
- Create: `Modules/Core/tests/Stubs/VendorLayout/vendor/getlaraplate/laraprobe/{module.json,composer.json,app/Filament/ProbePlugin.php,app/Models/Gadget.php}`
- Create: `Modules/Core/tests/Support/UsesVendorLayoutFixture.php`
- Modify: `Modules/Core/composer.json` (`autoload-dev`)
- Modify: `Modules/Core/app/Helpers/ModuleDatabaseActivator.php`, `Modules/Core/app/Filament/Services/ModuleVersionCatalog.php`, `Modules/Core/app/Support/ComputedColumnGuard.php`, `Modules/Core/app/Overrides/ListCommand.php`
- Modify: `Modules/AI/app/Helpers/helpers.php`, `Modules/AI/app/Services/DocumentationService.php`, `Modules/AI/app/Services/Assistance/Policies/AssistanceContextPolicy.php`
- Test: `Modules/Core/tests/Feature/VendorLayout/VendorLayoutSitesTest.php`, `Modules/AI/tests/Unit/VendorLayoutDocumentationPathsTest.php`

**Interfaces:**
- Produces: the fixture module, named `Probe` in `module.json`, in a directory named `laraprobe` under a path containing `/vendor/`, root `Laraplate\Probe\`, with `providers: []`, `laraplate_owned: true`, `ProbePlugin` and a `Gadget` model. `autoload-dev` maps `Laraplate\Probe\` to its `app/`.
- Produces: the trait `UsesVendorLayoutFixture` with `protected function useVendorLayoutFixture(): void`. It sets `modules.scan.enabled` true and `modules.scan.paths` to the fixture's `vendor/getlaraplate/*`, binds a fresh `Nwidart\Modules\Laravel\LaravelFileRepository` as `RepositoryInterface` and `modules`, flushes `IModuleNamespaceResolver`, and enables `Probe` through the activator. Tasks 5, 6 and 7 use it.

- [x] **Step 1: Write the failing tests** in `VendorLayoutSitesTest.php`, each calling `useVendorLayoutFixture()`:
  - `it names vendor modules from module.json when the database activator syncs`: `ModuleDatabaseActivator::getAllModulesNames()` contains `Probe` and no `laraprobe`; after `syncModules()` the modules table has an active `Probe` row.
  - `it reads names without building modules when the database activator is the configured one`: with `modules.activator` set to `database`, resolving `ActivatorInterface` returns, and does not recurse.
  - `it lists the version of a vendor module`: `ModuleVersionCatalog` reports `Probe` with the fixture's `composer.json` version.
  - `it treats methods declared in a vendor module as Laraplate code`: `ComputedColumnGuard` accepts a method of `Laraplate\Probe\Models\Gadget`, and still rejects one declared in a file of `vendor/laravel/framework`.
  - `it keeps vendor module commands in the filtered list`: `ListCommand::isInternalCommand` is true for a command class file inside the fixture.
- [x] **Step 2: Write the failing tests** in `VendorLayoutDocumentationPathsTest.php`:
  - `it reads the AI vendor from the module without a Modules path`: `rag_paths()` does not read `base_path('Modules/AI/composer.json')` and returns the same list as today in the host.
  - `it keys vendor module documentation by module name`: `DocumentationService::prefixFromHelperPath('<base>/vendor/getlaraplate/laracms/docs/rag')` is `faq-module-CMS`; the `Modules/CMS/docs/rag` form keeps `faq-module-CMS`.
  - `it treats a vendor path as sensitive`: `AssistanceContextPolicy` flags a path under `vendor/`.
- [x] **Step 3: Run** `vendor/bin/pest Modules/Core/tests/Feature/VendorLayout Modules/AI/tests/Unit/VendorLayoutDocumentationPathsTest.php`. Expected: FAIL.
- [x] **Step 4: Fix the activator.** `getAllModulesNames()` returns the `name` of each entry of `app(RepositoryInterface::class)->getModuleJsonFiles()`. That call is safe in both activator modes, unlike `all()` or `scan()`, which recurse under `database`.
- [x] **Step 5: Fix the other sites.** `ModuleVersionCatalog` takes names and paths from the repository. `ComputedColumnGuard` and `ListCommand` treat a file as Laraplate's when `IModuleNamespaceResolver::moduleOfPath($file)` is not null, before the `/vendor/` test. `rag_paths()` drops the `base_path('Modules/AI/composer.json')` fallback and guards a null `find('AI')`. `prefixFromHelperPath` asks `moduleOfPath` first and keeps the regex as fallback. The policy regex adds `vendor`.
- [x] **Step 6: Run** the two test files, then `vendor/bin/pest Modules/Core/tests Modules/AI/tests --exclude-filter=SwitchVerifierPerLocale`. Expected: PASS, failures no worse than the baseline of 62 in Core and 3 in AI.
- [x] **Step 7: Commit** in Core: `fix(core): take module names and paths from the repository in the vendor layout`. In AI: `fix(ai): find documentation and the AI vendor in the vendor layout`.

### Task 5: Filament plugins registered by Core

**Files:**
- Create: `Modules/Core/app/Filament/Support/ModuleFilamentPlugins.php`
- Modify: `config/filament-modules.php` (`auto-register-plugins` to false)
- Test: `Modules/Core/tests/Feature/VendorLayout/ModuleFilamentPluginsTest.php`

**Interfaces:**
- Consumes: `useVendorLayoutFixture()` (Task 4).
- Produces: `final class ModuleFilamentPlugins` with `public function forEnabledModules(): list<Filament\Contracts\Plugin>`. For each enabled module it globs `<module path>/<generator path of filament, default app/Filament>/*Plugin.php`, resolves each file with `ModuleClassNames::classFromPath`, and keeps instantiable classes implementing `Plugin`, built through their static `make()` when present. Task 9's panel calls it.

- [x] **Step 1: Write the failing tests:**
  - `it returns the plugin of every enabled module`: the plugin ids include those of `CorePlugin`, `CMSPlugin`, `CRMPlugin`, `ERPPlugin`, `MESPlugin`, `SAOPlugin` and `ShopPlugin`.
  - `it finds the plugin of a vendor module named unlike its directory`: with the fixture, it includes `ProbePlugin`'s id.
  - `it skips the plugins of disabled modules`: with `Probe` disabled, `ProbePlugin` is absent.
  - `it finds the plugin of an application module`: a module generated into a temporary `Modules/Blog` with `Modules\Blog\Filament\BlogPlugin` is included.
- [x] **Step 2: Run** `vendor/bin/pest Modules/Core/tests/Feature/VendorLayout/ModuleFilamentPluginsTest.php`. Expected: FAIL, class not found.
- [x] **Step 3: Implement `ModuleFilamentPlugins`.** Wire it into the host `AdminPanelProvider` with `->plugins(app(ModuleFilamentPlugins::class)->forEnabledModules())`. Set `auto-register-plugins` to false. Keep `ModulesPlugin::make()` for its panel discovery.
- [x] **Step 4: Run** the test, then `vendor/bin/pest Modules/Core/tests/Feature/Filament`. Expected: PASS.
- [x] **Step 5: Commit** in Core: `feat(core): register module Filament plugins from the module repository`. In the host: `chore: let Core register the module Filament plugins`.

### Task 6: Swagger documents and the write guard

**Files:**
- Create: `Modules/Core/app/Support/SwaggerDocumentPaths.php`, `Modules/Core/app/Support/ModuleWriteGuard.php`, `Modules/Core/app/Exceptions/ModuleNotWritableException.php`
- Modify: `Modules/Core/app/Helpers/helpers.php` (`swagger_doc_path`), `Modules/Core/app/Console/SwaggerGenerateCommand.php`, and the writing commands: `TranslationMakeCommand`, `MakeModelTranslatableCommand`, `ModelMakeCommand`, `Locking/Console/LockedAddCommand`, `SoftDeletes/Console/ModelSoftDeletesAddCommand`, `SoftDeletes/Console/ModelSoftDeletesRemoveCommand`, `DeclareModelColumnsCommand`, `TranslationsCheckCommand`
- Test: `Modules/Core/tests/Feature/VendorLayout/SwaggerDocumentPathsTest.php`, `Modules/Core/tests/Feature/VendorLayout/ModuleWriteGuardTest.php`

**Interfaces:**
- Produces: `final readonly class SwaggerDocumentPaths` with `read(string $module): string` and `write(string $module): string`. For `App`, both are `resource_path('swagger/App-swagger.json')`. For a module, `write` is the application's `resource_path('swagger/<M>-swagger.json')` when the module path is under `base_path('vendor')`, else the module's own `resources/swagger/<M>-swagger.json`. `read` is the application file when it exists, else the module's shipped file. `swagger_doc_path()` returns `read()`.
- Produces: `final readonly class ModuleWriteGuard` with `assertWritable(string $path): void`. It throws `Laraplate\Core\Exceptions\ModuleNotWritableException` when `realpath` of the nearest existing parent lies under `base_path('vendor')`. The message names the module and says to copy or extend the class in the application.

This refines the spec's "module documents move to the application's `resources/swagger/`": the documents committed in the module repositories keep shipping and stay readable. Only generation into `vendor/` moves, so the development host keeps committing them where they are.

- [x] **Step 1: Write the failing tests:**
  - `it writes a vendor module document into the application`: with the fixture, `write('Probe')` is under `resource_path('swagger')`.
  - `it keeps writing a host module document into the module`: `write('Core')` is `module_path('Core', 'resources/swagger/Core-swagger.json')`.
  - `it reads the application copy before the shipped document`, then `it falls back to the shipped document`.
  - `it refuses to write inside vendor` with the exception class and message. Then a dataset over the eight writing commands, targeting `Probe`, each asserting a non-zero exit, the message, and no new file under the fixture.
  - `it lets generators write into an application module`: `make:translation` on a temporary `Modules/Blog` succeeds.
- [x] **Step 2: Run** `vendor/bin/pest Modules/Core/tests/Feature/VendorLayout/SwaggerDocumentPathsTest.php Modules/Core/tests/Feature/VendorLayout/ModuleWriteGuardTest.php`. Expected: FAIL.
- [x] **Step 3: Implement the two classes.** `SwaggerGenerateCommand` writes to `write()`; line 259 compares with `read()`. Each listed command calls `assertWritable` on every target path before its first write. `filament:make-resources` keeps its own refusal.
- [x] **Step 4: Run** the two tests and `vendor/bin/pest Modules/Core/tests/Feature/Console`. Expected: PASS.
- [x] **Step 5: Commit** in Core: `feat(core): keep generated files out of vendor modules`.

### Task 7: Configuration merge and the per-file audit

**Files:**
- Modify: `Modules/Core/app/Overrides/ServiceProvider.php` (`registerConfig`, `mergeConfigFrom`)
- Create: `Modules/Core/config/database.php`, `Modules/Core/config/laraplate.php`
- Create: `Modules/Core/resources/install/config/{modules.php,filament-modules.php,horizon.php}`
- Modify: `config/*.php` of the host, per the audit
- Test: `Modules/Core/tests/Unit/Overrides/ModuleConfigMergeTest.php`, `tests/Unit/HostConfigurationWinsTest.php`

**Interfaces:**
- Produces: the merge rule. The application's value wins for every key it sets; Core fills only missing keys, recursively in associative arrays; a list is taken whole from the side that has it, application first.
- Produces: publish tags. Each module's configuration files are published under `<module-lowercase>-config`, for example `core-config`. The install templates are published under `laraplate-install-config`. Task 15 publishes these.
- Produces: `config('laraplate.panel')` with keys `enabled` (default `false`), `default` (`false`), `id` (`admin`), `path` (`admin`), `guard` (`admin`) and `vite_theme` (`null`). Task 9 reads it.
- Produces: Core's `auth.php` defines the `admin` guard, session driver, `users` provider, so an application without one gets it.

- [x] **Step 1: Audit the 17 host files.** Compare each with the Laravel 13 default, from `vendor/laravel/framework/config/<name>.php`, and with Core's same-named file. Sort each as dropped, Core default, install template or the application's own. Write the table under this task. Starting points from research: `modules.php`, `filament-modules.php` and `horizon.php` become install templates; `ide-helper.php` stays in the host; the extra `database.php` connections, Oracle, the two DB2 ones and the Redis `cache`, `queues` and `sessions` connections, become a Core default; `queue.php`, `cache.php` and `session.php` stay the application's, and the install command prints their Laraplate keys. List every key where Core and the host disagree today; Core wins today.
- [x] **Step 2: Write the failing tests:**
  - `ModuleConfigMergeTest`: `it lets the application value win`, `it fills keys the application lacks`, `it fills nested keys of an associative array`, `it takes a list whole from the application`, `it registers config without a generator path`, `it publishes each module config under its own tag`.
  - `HostConfigurationWinsTest`, `it keeps every value the host configuration sets`: for each host file Core also ships, every leaf the host file returns equals `config('<file>.<key>')` after boot.
- [x] **Step 3: Run** both. Expected: FAIL on the merge direction and the tags.
- [x] **Step 4: Settle the disagreements** listed in Step 1 one by one: move the value Laraplate needs into the host file, or drop the host key. Record each decision in the table.
- [x] **Step 5: Implement the merge, the tags and a `registerConfig` that defaults the generator path to `config`.** Add the two new Core files and the three templates. The `modules.php` template enables the scan with `base_path('vendor/getlaraplate/*')`, keeps `base_path('Modules')` for the application's modules, names the Laraplate activators, and points `stubs.path` at `base_path('vendor/getlaraplate/laracore/stubs')`.
- [x] **Step 6: Run** both tests, then `vendor/bin/pest Modules/Core/tests tests/Unit`. Expected: PASS, no new failure over the baseline.
- [x] **Step 7: Commit** in Core: `feat(core): let application configuration win over module defaults`. In the host: `chore: settle configuration keys Core now leaves to the application`.

**Audit (2026-12-21).** Each host file compared, leaf by leaf after evaluation and as text, with `vendor/laravel/framework/config/<name>.php` (or the owning package's file) and with every module file merged under the same key.

| Host file | Against the default | Module file merged under the same key | Sorted as | Decision |
|---|---|---|---|---|
| `app.php` | `name` Laraplate, `maintenance` cache/redis, `trusted_proxies`, `default_locale` | Core `app.php` (`logo`, `brand_icons`, `favicon`) | application's own | `default_locale` (read by `LocaleContext` and the Core seeder) moves to Core's `app.php` and leaves the host. `trusted_proxies` stays for Task 8. |
| `auth.php` | the default plus the `api` (Sanctum) and `admin` guards | Core `auth.php` (`providers.users`, same value) | dropped | Core's `auth.php` defines `admin` and `api` (`AuthenticateApiRequest` uses `api`); the rest is the default. File deleted. |
| `cache.php` | `sessions` store on Redis, `failover` order, `duration` registry | Core `cache.php` (`duration.short/medium/long`) | application's own; install prints keys | Disagreement: `duration.short` host 60, Core `env('CACHE_DURATION_SHORT', 10)`, 10 in effect. The registry is Core's: `day` and `forever` move to Core's `cache.php`, the block leaves the host, 10 stays in effect. |
| `cors.php` | `max_age` 7200 | none | application's own | Stays. |
| `database.php` | UTC session timezones, pgsql `options`, sqlsrv `encrypt`, `oracle`, `db2`, `db2_luw`, Redis `cache`/`queues`/`sessions` prefixes | Core `database.php` (new) | Core default, and the host keeps its copy | The six connections become Core's `database.php`. The host keeps them: modules register after the activator has opened the default connection and the default cache store, so a connection used as either must be in the application's file. Verified: `DB_CONNECTION=db2_luw` with the connection only in Core gives `Database connection [db2_luw] not configured` from `ModuleDatabaseActivator` (`database`), and the multi activator logs it and silently falls back to the file. The host's CI and `phpunit.db2.xml` run on `db2_luw` and `db2`, and its cache and sessions are on Redis. |
| `filament-modules.php` | `auto-register-plugins` false, `use-top-navigation` false, `panels.group` | none | install template | Copied unchanged to `resources/install/config/`. |
| `filament.php` | equal (a commented line; two keys the package default adds) | none | dropped | Deleted. |
| `filesystems.php` | equal (`url` without `rtrim`) | CMS `filesystems.php` (`media-library` disk) | dropped | Deleted. |
| `horizon.php` | the Laraplate supervisors and queues | none | install template | Copied unchanged; the host keeps its own. |
| `ide-helper.php` | development settings | none | application's own | Stays in the host. |
| `logging.php` | an older skeleton (`days`, `with`) | Core `logging.php` (`gelf`, `slow_queries` channels) | application's own | Stays; no key collides. |
| `mail.php` | a subset of the default (no `retry_after`, no `markdown`) | none | dropped | Deleted; the failover and round-robin mailers gain the default `retry_after` 60. |
| `modules.php` | Laraplate activators, Core stubs, scan off, `MODULES_ACTIVATOR` | none | install template | Template: scan on `base_path('vendor/getlaraplate/*')`, `paths.modules` `base_path('Modules')`, the three activators, `stubs.path` `base_path('vendor/getlaraplate/laracore/stubs')`. The composer `vendor` and `author` defaults become `app` and empty: an application's own modules are not Laraplate's. The host keeps its own. |
| `queue.php` | `retry_after` 1000, `after_commit`, Redis `queues`, `failover` order | none | application's own; install prints keys | Stays. |
| `sanctum.php` | stateful domains from `APP_URL` and `FRONTEND_URL`, `PreventRequestForgery` | none | application's own | Stays. |
| `services.php` | equal (key order) | Core `services.php` (Socialite), CMS `services.php` (`geocoding`) | dropped | Deleted. |
| `session.php` | Redis driver and `sessions` connection and store | none | application's own; install prints keys | Stays. |

Module files that collide with a host file today: Core `app`, `auth`, `cache`, `logging`, `services`, `database` (new); CMS `filesystems`, `services`. The only value where Core won over a host file was `cache.duration.short`.

Module files that collide with a package default instead: Core `fortify`, `scout`, `elastic.client`, `elastic.scout_driver`, `laravel-impersonate`. Those packages register before Nwidart (Composer order), so their defaults are already in the repository when Core merges. A rule of "the repository's value wins" would have let Fortify's defaults (`registration`, `views` true, `home` `/home`, empty `prefix`) and Scout's `after_commit` false replace Core's. The merge therefore takes the application's value from the application's own file, `config/<key>.php`: the module wins over framework and package defaults, the application file wins over both, a list is taken whole. Fortify's `features` used to be merged by index into a seven-item list with duplicates; it is now Core's three, and Core's boot sets it anyway.

Key order: the merged array keeps the order the configuration already has and appends the module's keys. `lab404/laravel-impersonate` takes the first guard of `auth.guards` with a user, and with Core's keys first `api` (Sanctum, which reads the `web` session) came before `web`: impersonation failed on `quietLogout()` (caught by the first full run, `ImpersonatorAttributionTest`, `HistoryImpersonatorTest`).

Effective configuration of the host, dumped before and after: unchanged except `laraplate.panel` (new), `mail.mailers.{failover,roundrobin}.retry_after` (60, from the dropped `mail.php`) and the order of `auth.guards`, `web, api, admin, sanctum` before, `web, sanctum, admin, api` after, the order a fresh application's `auth.php` gives.

### Task 8: Skeleton logic into Core

**Files:**
- Create: `Modules/Core/app/Providers/ApplicationIntegrationServiceProvider.php`, listed in Core's `module.json` `providers`
- Modify: `bootstrap/app.php`, `bootstrap/providers.php`, `app/Providers/AppServiceProvider.php`, `config/app.php`, `.env.example`
- Test: `Modules/Core/tests/Feature/Bootstrap/ApplicationIntegrationTest.php`

**Interfaces:**
- Consumes: the Task 1 outcome.
- Produces: the `auth` group: `Authenticate` prepended, then `EncryptCookies`, `AddQueuedCookiesToResponse`, `StartSession`, `ShareErrorsFromSession`, `PreventRequestForgery`, `SubstituteBindings` and `auth.session`. The `info` group: `EncryptCookies`, `AddQueuedCookiesToResponse`, `StartSession`, `ShareErrorsFromSession` and `SubstituteBindings`. Both are added with `prependMiddlewareToGroup` and `pushMiddlewareToGroup`, which skip duplicates.

- [x] **Step 1: Write the failing tests:**
  - `it defines the auth and info middleware groups in order`: `Route::getMiddlewareGroups()` holds the exact lists above.
  - `it adds the validation context to a validation exception`: the handler's context for a `ValidationException` has `validation_summary` and `validation_errors`, and for a `ContextualValidationException` also `validation_context`.
  - `it warns when retry_after does not exceed the longest Horizon timeout`: a `WorkerStarting` event with a short `retry_after` logs the warning.
  - `it trusts proxies only when TRUSTED_PROXIES is set`: with `app.trusted_proxies` null, `TrustProxies` keeps its default; with `10.0.0.1`, the request trusts it.
  - `it gets impersonation from package discovery`: `app()->getProviders(ImpersonateServiceProvider::class)` is not empty with `bootstrap/providers.php` reduced to `AppServiceProvider`.
- [x] **Step 2: Run** `vendor/bin/pest Modules/Core/tests/Feature/Bootstrap/ApplicationIntegrationTest.php`. Expected: FAIL.
- [x] **Step 3: Implement the provider.** The context goes through `ExceptionHandler::buildContextUsing`; it calls `ValidationExceptionDescriber::describe`, as `bootstrap/app.php` lines 91-108 do today.
- [x] **Step 4: Slim the host.** `bootstrap/app.php` keeps `throttleWithRedis()` and the `web` `auth.session` append, which belong to the application; the groups and the context go. The early hook went in Task 1 under outcome A; under B, Task 12 removes it. `AppServiceProvider` loses the warning and the proxies. `config/app.php` becomes `env('TRUSTED_PROXIES')`; `.env.example` keeps `TRUSTED_PROXIES=127.0.0.1,::1`. `bootstrap/providers.php` drops `ImpersonateServiceProvider`.
- [x] **Step 5: Run** the test, then `vendor/bin/pest tests Modules/Core/tests`. Expected: PASS, no new failure.
- [x] **Step 6: Commit** in Core: `feat(core): carry the middleware groups, validation context and proxies`. In the host: `refactor: move skeleton logic into Core`.

### Task 9: The panel in Core

**Files:**
- Create: `Modules/Core/app/Providers/Filament/LaraplatePanelProvider.php`. Task 17 moved it to `Modules/Core/app/Filament/LaraplatePanelProvider.php`: see its divergence in the delivery status.
- Create: `Modules/Core/resources/dist/{admin.css,sidebar-scroll.js,sidebar-accordion.js}`, moved from the host's `public/`
- Delete: `app/Providers/Filament/AdminPanelProvider.php`, `public/css/admin.css`, `public/js/sidebar-scroll.js`, `public/js/sidebar-accordion.js`
- Delete: `Modules/Core/{package.json,vite.config.js}`, `Modules/ERP/{package.json,vite.config.js}`. They are dead scaffolds: neither module has `resources/assets`, and nothing outside the two configs names `build-core` or `build-business`.
- Create: `config/laraplate.php` in the host, panel enabled, default true, `vite_theme` `resources/css/app.css`
- Test: `Modules/Core/tests/Feature/Filament/LaraplatePanelProviderTest.php`

**Interfaces:**
- Consumes: `config('laraplate.panel')` (Task 7), `ModuleFilamentPlugins::forEnabledModules()` (Task 5).
- Produces: `class LaraplatePanelProvider extends PanelProvider`, not final, so an application can extend it and set `laraplate.panel.provider` to its subclass. Core's provider registers `config('laraplate.panel.provider', LaraplatePanelProvider::class)` only when `laraplate.panel.enabled` is true. The panel is the host's today, with id, path, guard and `default()` taken from configuration.

- [x] **Step 1: Write the failing tests:**
  - `it registers no panel when disabled`: `Filament::getPanel('admin', isStrict: false)` is null.
  - `it registers the panel with id and path from configuration`: with `id` `backoffice` and `path` `bo`, the panel exists with that path.
  - `it makes the panel default only when configured`.
  - `it uses the admin guard Core defines`: `config('auth.guards.admin')` exists and the panel's guard is `admin`.
  - `it carries the Core and module plugins`: the plugin ids include the four Core plugins and those of Task 5.
  - `it registers its assets from the package`: `FilamentAsset::getStyles(['getlaraplate/laracore'])` holds `admin-css` with a local path under Core; `app-css` is registered only when `vite_theme` is set.
  - `it lets an application subclass replace the panel`: with `laraplate.panel.provider` set to a stub subclass in `Modules/Core/tests/Stubs/`, that subclass is registered.
- [x] **Step 2: Run** `vendor/bin/pest Modules/Core/tests/Feature/Filament/LaraplatePanelProviderTest.php`. Expected: FAIL.
- [x] **Step 3: Move the provider and the assets, and delete the dead Vite scaffolds.** Panel discovery of `app_path('Filament/Resources')` and `app_path('Filament/Pages')` stays, so the application's own resources still appear.
- [x] **Step 4: Run** the test and `vendor/bin/pest Modules/Core/tests/Feature/Filament tests`. Run `php artisan filament:assets` and check that `public/` gets the three files. Expected: PASS.
- [x] **Step 5: Commit** in Core: `feat(core): ship the backoffice panel behind a flag`. In the host: `refactor: use the Core panel`.

### Task 10: Personal access tokens migration

**Files:**
- Create: `Modules/Core/database/migrations/2025_03_06_214617_create_personal_access_tokens_table.php`
- Delete: the host's file of the same name
- Modify: `Modules/Core/database/migrations/2026_12_19_100000_rename_stored_core_class_names.php` (a `hasTable` guard per table)
- Test: `Modules/Core/tests/Feature/Migrations/PersonalAccessTokensMigrationTest.php`

- [x] **Step 1: Write the failing tests:** `it creates the table when it is missing`; `it adds allowed_cidrs when the table exists without it`; `it changes nothing when both exist`; `it skips the rename of a table that does not exist`.
- [x] **Step 2: Run** `vendor/bin/pest Modules/Core/tests/Feature/Migrations/PersonalAccessTokensMigrationTest.php`. Expected: FAIL.
- [x] **Step 3: Write the migration** with the same file name as the host's, so an installation that already ran it does not run it again. The table matches Sanctum's stub plus `json('allowed_cidrs')->nullable()`. Add the guards.
- [x] **Step 4: Compare** the host's `users`, `cache` and `jobs` migrations with the Laravel 13 stubs. Write the differences under this task. They stay in the host, because they are the application's.
- [x] **Step 5: Run** the test and `vendor/bin/pest Modules/Core/tests/Feature/Migrations`. Expected: PASS.
- [x] **Step 6: Commit** in Core: `feat(core): own the personal access tokens table`. In the host: `chore: drop the host copy of the tokens migration`.

**Findings (Step 4).** Sanctum 4 does not load its migration: `SanctumServiceProvider` only calls `publishesMigrations()` (tag `sanctum-migrations`, run by `install:api`). A consumer that ran `install:api` therefore has a published copy under another file name and a table without `allowed_cidrs`; the Core migration completes it. `down()` removes only `allowed_cidrs`, because the file cannot tell afterwards whether it created the table. A consumer who publishes Sanctum's migration after Core's earlier-dated one would hit "table exists": the install command (Task 15) must not publish it.

Sources: the Laravel 13 skeleton (`laravel/laravel`) is not on this machine. The framework stubs (`laravel/framework` v13.46.0: `Queue/Console/stubs/{jobs,batches,failed_jobs}.stub`, `Cache/Console/stubs/cache.stub`) cover `cache` and `jobs`; `nunomaduro/collision`'s `tests/LaravelApp` (a `laravel/laravel` copy requiring `laravel/framework ^13.17`) gives the skeleton's `users` migration and confirms the other two.

| Migration | Host | Laravel 13 | Why it stays in the host |
|---|---|---|---|
| `users` | table names from `CoreTables`, same values (`users`, `password_reset_tokens`, `sessions`) | same columns | only style differs (`declare(strict_types=1)`, `static` closures, `void` return types); the schema is identical |
| `cache` and `cache_locks` | `integer('expiration')`, no index | `bigInteger('expiration')->index()` | the application's cache schema |
| `jobs` | `unsignedTinyInteger('attempts')` | `unsignedSmallInteger('attempts')` | the application's queue schema |
| `failed_jobs` | `text('connection')`, `text('queue')`, no composite index | `string('connection')`, `string('queue')`, `index(['connection', 'queue', 'failed_at'])` | the application's queue schema |
| `job_batches` | same | same | none |

All differences are the application's own: a consumer keeps its skeleton's versions, and Core must not depend on any of them.

The `Schema::hasTable` guards of Step 3 were not added to the rename migration, because the rewriter already skips a missing table or column (`StoredClassNameRewriter::hasColumn`), and the test pins that behaviour.

### Task 11: Username backfill

**Files:**
- Create: `Modules/Core/app/Database/UsernameBackfill.php`
- Modify: `Modules/Core/database/migrations/2024_03_30_150000_integrate_users_table.php`, `Modules/Core/app/Observers/UserObserver.php`
- Test: `Modules/Core/tests/Feature/Migrations/UsernameBackfillTest.php`, group `engines`; `Modules/Core/tests/Feature/Observers/UserObserverTest.php`

**Interfaces:**
- Produces: `final class UsernameBackfill` with `public function plan(string $table): array{rows: int, suffixed: int}` and `public function run(string $table, int $chunk = 500): int`, which returns the rows filled, and `public function candidate(?string $name, int $id, Closure $isTaken): string`, the rule below for one row, where `$isTaken(string $lowercase): bool`. Task 16 shows the `plan()` counts.
- Produces: `UserObserver` stops deriving `username` from the email, decided with the maintainer on 2026-12-21. A new user without a username gets the same rule as the backfill. Its `id` is unknown in `creating`, so `creating` sets the slug of `name` when it is usable and free, else a placeholder `pending-` plus a UUID; `created` replaces the placeholder with `candidate(name, id, ...)` through `saveQuietly()`.

Rule, from the spec: process rows with a null `username` by ascending `id`, soft-deleted rows included. Base is `Str::slug($name)`, or `user-{id}` when `name` is null, its slug is empty or `name` contains `@`. Taken names are compared lowercase. A taken base gets `-{id}`; a result still taken gets `-{id}` again, until free.

- [x] **Step 1: Write the failing tests:**
  - `it slugs the name`: `José Núñez` gives `jose-nunez`.
  - `it lets the lowest id keep a shared name`: ids 1 and 2 named `Anna Rossi` give `anna-rossi` and `anna-rossi-2`.
  - `it counts soft-deleted rows as taken`.
  - `it uses user-id for a null, empty or email-like name`: `null`, `'!!!'` and `a@b.it` give `user-{id}`.
  - `it suffixes again when the suffixed name is taken`: an existing `anna-rossi-2` makes id 2 `anna-rossi-2-2`.
  - `it compares taken names lowercase`.
  - `it resumes after the column exists`: with `username` added nullable and half the rows filled, rerunning the migration fills the rest and enforces `NOT NULL` and the unique index `{table}_username_UN`.
  - `it plans the counts`: `plan()` on the fixture rows returns the expected `rows` and `suffixed`.
- [x] **Step 2: Write the failing observer tests** in `UserObserverTest.php`: `it fills username from the name of a new user`; `it suffixes the id when the name is taken`; `it uses user-id when the name holds an email`; `it keeps a username given explicitly`; `it never derives username from the email`: a user created with name `null` and email `mario.rossi@example.com` gets `user-{id}`, and no username contains `mario`.
- [x] **Step 3: Run** `vendor/bin/pest Modules/Core/tests/Feature/Migrations/UsernameBackfillTest.php Modules/Core/tests/Feature/Observers/UserObserverTest.php`. Expected: FAIL.
- [x] **Step 4: Implement.** `UserObserver` uses `candidate()` as described above. The migration adds `username` nullable when missing, calls `run()`, then changes it to `NOT NULL` and adds the unique index when absent. Its other columns are unchanged.
- [x] **Step 5: Run** both tests on sqlite, then `vendor/bin/pest Modules/Core/tests/Feature/Observers Modules/Core/tests/Feature/Auth`. Then the backfill test on MySQL and PostgreSQL through the CI job of Task 17, and on DB2 through `db2-luw.yml`. Expected: PASS on each.
- [x] **Step 6: Commit** in Core: `feat(core): fill usernames from names, never from emails`.

### Task 12: Bootstrap provider and the queue list

**Files:**
- Create: `Modules/Core/app/Install/LaraplateBootstrapServiceProvider.php`, `Modules/Core/app/Install/Console/QueuesCommand.php`
- Modify: `Modules/Core/composer.json` (`extra.laravel.providers`), the host `composer.json` (`dev` script)
- Test: `Modules/Core/tests/Feature/Install/BootstrapProviderTest.php`

**Interfaces:**
- Produces: `LaraplateBootstrapServiceProvider`, the only entry of Core's `extra.laravel.providers`. It registers `laraplate:install` (Task 13) and `laraplate:queues`. When running in the console and `CoreServiceProvider` is not loaded, it prints one line: `Laraplate is installed but not set up. Run: php artisan laraplate:install`. Under outcome B of Task 1, its `register()` also registers the four early providers, and the hook leaves `bootstrap/app.php` in this task. The classes live in `app/Install/`, outside Core's command scan of `app/Console`, so they are registered once.
- Produces: `laraplate:queues`, which prints the unique queue names of `config('horizon.defaults')` as one comma-separated line.

- [x] **Step 1: Write the failing tests:** `it is the only provider Core declares for discovery`; `it registers the install and queues commands`; `it prints the setup notice when Core is not loaded`; `it stays quiet when Core is loaded`; `it prints the supervised queues once each`; and, in `tests/Unit/HostComposerManifestTest.php`, `it reads the dev queue list from Core`: the `dev` script calls `php artisan laraplate:queues` and names no queue.
- [x] **Step 2: Run** `vendor/bin/pest Modules/Core/tests/Feature/Install/BootstrapProviderTest.php tests/Unit/HostComposerManifestTest.php`. Expected: FAIL.
- [x] **Step 3: Implement.** The host `dev` script uses `--queue=$(php artisan laraplate:queues)`. Add `media-library` to the Horizon `default` supervisor, the queue research found unsupervised, and extend `HorizonSupervisesEveryQueueTest` with `config('media-library.queue_name')`.
- [x] **Step 4: Run** the tests and `vendor/bin/pest tests/Unit/HorizonSupervisesEveryQueueTest.php`. Expected: PASS.
- [x] **Step 5: Commit** in Core: `feat(core): add the bootstrap provider and the queue list`. In the host: `chore: read the dev queue list from Core`.

### Task 13: Install command skeleton and preflight

**Files:**
- Create: `Modules/Core/app/Install/Console/InstallCommand.php`, `Modules/Core/app/Install/InstallPreflight.php`, `Modules/Core/app/Install/Contracts/{PlatformFacts.php,ProcessRunner.php}`, `Modules/Core/app/Install/{RuntimePlatformFacts.php,SymfonyProcessRunner.php,ProcessResult.php,InstallReport.php}`
- Create: `Modules/Core/tests/Support/InstallSandbox.php`, `Modules/Core/tests/Stubs/Install/{FakePlatformFacts.php,FakeProcessRunner.php}`
- Test: `Modules/Core/tests/Feature/Install/PreflightTest.php`

**Interfaces:**
- Produces: `laraplate:install` with the options `--modules=`, `--pretend`, `--migrate`, `--patch-user` and `--continue`, the last internal. It extends `Laraplate\Core\Overrides\Command`.
- Produces: `interface PlatformFacts` with `phpVersion(): string`, `laravelVersion(): string`, `loadedExtensions(): list<string>` and `isInstalled(string $package): bool`.
- Produces: `interface ProcessRunner` with `run(list<string> $command, string $cwd): ProcessResult`. `ProcessResult` is a readonly value with `exitCode`, `output` and `errorOutput`. Every child process, `composer` and `php artisan`, goes through it.
- Produces: `final class InstallReport`, which collects every planned write as a path plus a unified diff and every printed instruction. Under `--pretend` the command prints it and writes nothing.
- Produces: `final readonly class InstallPreflight` with `check(): list<string>`, which returns failure reasons; empty means pass.
- Produces: the test helper `InstallSandbox`, which builds a temporary application tree, with `composer.json`, `app/Models/User.php`, `config/` and `database/migrations/`, and points `app()->setBasePath()` at it, as `EnvFillCommandTest` does. Tasks 14 to 16 use it.

Preflight checks: PHP `>= 8.5`, Laravel `^13`, the extensions `pcntl`, `posix`, `redis`, `sockets` and `intl`, neither `laravel/breeze` nor `laravel/jetstream` installed, and the `users` table. When `users` exists, `id` must be an unsigned big integer with auto-increment; when it does not, a migration creating it must exist in `database/migrations`.

- [x] **Step 1: Write the failing tests**, one per failure, each asserting the reason, a non-zero exit and an unchanged sandbox: `it stops on PHP older than 8.5`, `it stops on a missing extension`, `it stops when Breeze is installed`, `it stops when Jetstream is installed`, `it stops on UUID user keys`, `it stops on ULID user keys`, `it stops when no users migration exists`. Then `it passes a default Laravel application`.
- [x] **Step 2: Run** `vendor/bin/pest Modules/Core/tests/Feature/Install/PreflightTest.php`. Expected: FAIL.
- [x] **Step 3: Implement** the command skeleton, which runs the preflight then stops, the two contracts with their runtime implementations bound in `LaraplateBootstrapServiceProvider`, and the two fakes.
- [x] **Step 4: Run** the test. Expected: PASS.
- [x] **Step 5: Commit** in Core: `feat(core): add laraplate:install with its preflight`.

### Task 14: Module choice and composer require

**Files:**
- Create: `Modules/Core/app/Install/ModuleCatalog.php`, `Modules/Core/app/Install/Contracts/ModuleDependencies.php`, `Modules/Core/app/Install/ComposerModuleDependencies.php`
- Modify: `InstallCommand.php`
- Test: `Modules/Core/tests/Feature/Install/ModuleChoiceTest.php`

**Interfaces:**
- Consumes: Core's `suggest` (Task 2), `ProcessRunner` and `InstallSandbox` (Task 13).
- Produces: `final readonly class ModuleCatalog` with `optional(): array<string, string>`, the `getlaraplate/*` entries of Core's `suggest` mapped to their descriptions, and `resolve(string $shortOrFull): string`, which takes `cms` or `getlaraplate/laracms`, case-insensitive, and throws on an unknown name.
- Produces: `interface ModuleDependencies` with `requires(string $package): list<string>`, the `getlaraplate/*` packages it requires directly. `ComposerModuleDependencies` runs `composer show --all --format=json <package>` through `ProcessRunner`.

- [x] **Step 1: Write the failing tests:**
  - `it forces core and offers the suggested modules`: the prompt, through `Prompt::fake`, lists the seven, and Core is always in the result.
  - `it adds required modules and says why`: choosing MES adds ERP and CRM, and the output names MES as the reason.
  - `it takes short and full names without interaction`: `--modules=cms,getlaraplate/laraerp` selects CMS, ERP and CRM.
  - `it installs core only without the flag when not interactive`.
  - `it rejects an unknown module name` with a non-zero exit.
  - `it prints the composer command and asks before running it`: the fake runner sees `composer require getlaraplate/laracore getlaraplate/laracms ...` only after a yes, then `php artisan laraplate:install --continue --modules=...` with the options forwarded.
  - `it skips composer for packages already installed`.
  - `it runs nothing under pretend`: the fake runner sees no call.
- [x] **Step 2: Run** `vendor/bin/pest Modules/Core/tests/Feature/Install/ModuleChoiceTest.php`. Expected: FAIL.
- [x] **Step 3: Implement**, using `Laravel\Prompts\multiselect` and `confirm`.
- [x] **Step 4: Run** the test. Expected: PASS.
- [x] **Step 5: Commit** in Core: `feat(core): choose modules and require them in laraplate:install`.

### Task 15: Configuration, scan, statuses and composer scripts

**Files:**
- Create: `Modules/Core/app/Install/Steps/{ConfigurationStep.php,ModuleStatusesStep.php,ComposerScriptsStep.php,BootstrapAppStep.php}`
- Modify: `InstallCommand.php`
- Test: `Modules/Core/tests/Feature/Install/ConfigurationStepTest.php`

**Interfaces:**
- Consumes: the publish tags and templates (Task 7), the Task 1 outcome, `InstallReport` (Task 13).
- Produces: `Modules/Core/app/Install/Contracts/InstallStep.php`. Each step implements `interface InstallStep` with `plan(InstallReport $report): void` and `apply(): void`; `plan` never writes.

Behaviour:
- A missing `config/modules.php`, `config/filament-modules.php`, `config/horizon.php` or `config/laraplate.php` is published from the templates; `laraplate.php` has `panel.enabled` true when the user accepts the panel. The panel is `default` when no other `PanelProvider` exists under `app/Providers`; otherwise the command asks, and warns when a panel already has the configured id.
- An existing `config/modules.php` gets a shown diff of the keys `scan`, `activator`, `activators` and `stubs`, and is changed only after a yes.
- Every other existing file is left alone; the command prints the keys Laraplate needs from it.
- `modules_statuses.json` gets Core and the chosen modules set to true, and keeps every other entry.
- `Modules/` is created; `bootstrap/cache/modules.php` is deleted and `php artisan config:clear` runs as a child process.
- `composer.json` gets `@php artisan filament:upgrade` in `post-autoload-dump` and `@php artisan vendor:publish --tag=laravel-assets --ansi --force` in `post-update-cmd`, after a shown diff and a yes.
- The lines for `throttleWithRedis()` and the `web` `auth.session` append are printed. Under outcome C, `BootstrapAppStep` offers the patch of the early providers: it shows the diff and asks; when declined, or when not interactive, it prints the lines and the command exits non-zero.

- [x] **Step 1: Write the failing tests** against `InstallSandbox`: `it publishes the missing templates`, `it never overwrites an existing config file`, `it asks before enabling the scan in an existing modules config`, `it narrows the scan to vendor getlaraplate`, `it keeps application entries in the statuses file`, `it asks before adding the composer scripts`, `it writes nothing under pretend` (every file hash unchanged), and, under outcome C only, `it exits non-zero when the bootstrap patch is declined` (not applicable: Task 1 outcome B, so `BootstrapAppStep` and its test are not built).
- [x] **Step 2: Run** `vendor/bin/pest Modules/Core/tests/Feature/Install/ConfigurationStepTest.php`. Expected: FAIL.
- [x] **Step 3: Implement the four steps.** Under outcome A or B, `BootstrapAppStep` does not exist; mark its test `- [-]` with the outcome.
- [x] **Step 4: Run** the test. Expected: PASS.
- [x] **Step 5: Commit** in Core: `feat(core): publish configuration and enable the scan in laraplate:install`.

### Task 16: User patcher, route conflicts and migrations

**Files:**
- Create: `Modules/Core/app/Install/Steps/{UserModelStep.php,RouteConflictsStep.php,MigrateStep.php}`, `Modules/Core/app/Install/{UserModelPatcher.php,UserModelPatch.php}`
- Create: `Modules/Core/tests/Stubs/Install/users/{Plain.php.txt,Final.php.txt,AlreadyCore.php.txt,OwnCasts.php.txt}`
- Modify: `InstallCommand.php`
- Test: `Modules/Core/tests/Feature/Install/UserModelPatcherTest.php`, `Modules/Core/tests/Feature/Install/InstallCommandTest.php`

**Interfaces:**
- Consumes: `UsernameBackfill::plan()` (Task 11), `InstallSandbox` and `ProcessRunner` (Task 13), `InstallStep` (Task 15), which the three new steps implement.
- Produces: `final readonly class UserModelPatcher` with `patch(string $source): UserModelPatch`. `UserModelPatch` is a readonly value with `?string $patched`, null when the source already extends Core's `User` or cannot be patched safely; `list<string> $overlaps`, the members Core's `User` also defines; and `bool $safe`. It works on the `nikic/php-parser` AST and prints with the format-preserving printer.

Order. The questions follow the spec. The writes go in a safe order: `composer require`, then `User`, then configuration and scan, then migrations. Once the scan is on, `CoreServiceProvider::register` throws for a `User` that does not extend Core's, so the model is patched first.

- [x] **Step 1: Write the failing tests** in `UserModelPatcherTest.php`:
  - `it rebases a plain model on core user`: the result extends `Laraplate\Core\Models\User`, imported as `CoreUser`, and keeps its own traits and members.
  - `it keeps a final model final`.
  - `it leaves a model that already extends core user unchanged`: `patched` is null and `safe` is true.
  - `it lists members core user also defines`: `OwnCasts` reports `casts` and `fillable`.
  - `it refuses a model it cannot parse safely`: `safe` is false.
- [x] **Step 2: Write the failing tests** in `InstallCommandTest.php`, end to end on `InstallSandbox` with the fake runner:
  - `it installs into a clean application`: `User` patched, templates published, statuses written, `migrate --force` run after a yes.
  - `it installs into an application with its own user and published auth config`: `auth.providers.users.model` keeps or is pointed at `App\Models\User`, and nothing else in `config/auth.php` changes.
  - `it shows backfill counts before migrating existing users`: with three rows, two sharing a name, the output says `3` rows and `1` with an id suffix.
  - `it reports routes that clash with laraplate routes`: an application `login` route is listed with its URI and name.
  - `it migrates without interaction only with the migrate flag`.
  - `it needs the patch user flag without interaction`: without `--patch-user` it prints the change and exits non-zero.
  - `it changes nothing on a second run`: every file hash is unchanged, no prompt is asked, the runner sees no `composer require`.
  - `it leaves files and database unchanged under pretend`.
- [x] **Step 3: Run** `vendor/bin/pest Modules/Core/tests/Feature/Install`. Expected: FAIL.
- [x] **Step 4: Implement.** `RouteConflictsStep` runs `php artisan route:list --json` as a child process and reports pairs where an application route and a route whose action is in `Laraplate\` share a method and URI, or a name.
- [x] **Step 5: Run** `vendor/bin/pest Modules/Core/tests/Feature/Install`. Expected: PASS.
- [x] **Step 6: Commit** in Core: `feat(core): patch the user model and migrate in laraplate:install`.

### Task 17: Fresh application in CI

**Files:**
- Create: `scripts/fresh-app/build.sh`, `scripts/fresh-app/checks.php`
- Create: `.github/workflows/fresh-app.yml`
- Modify: `.github/workflows/laravel.yml` (PHP 8.5, `submodules: recursive`, a MySQL and PostgreSQL matrix for the `engines` group)

**Interfaces:**
- Produces: `scripts/fresh-app/build.sh <target-dir> [--own-user]`. It runs `composer create-project laravel/laravel:^13 <target-dir>`, adds one path repository per `Modules/*` with `"options": {"symlink": false}` so the modules are copied into `vendor/` and their paths contain `/vendor/`, allows `php-http/discovery`, requires `getlaraplate/laracore` and the seven modules at `@dev`, then runs `php artisan laraplate:install --no-interaction --modules=ai,cms,crm,erp,mes,sao,shop --migrate --patch-user`. With `--own-user`, before the install it gives `App\Models\User` its own `casts()` and runs `php artisan config:publish auth`.
- Produces: `scripts/fresh-app/checks.php <target-dir>`, which boots the application and exits non-zero on the first failed check, printing it.

Checks, from spec decision 3: every module is enabled in the `modules` table after the first migration; `models()` returns at least one model of each module; `route:list` has a route of Core, CMS, ERP and SAO; the `admin` panel has the plugin of each module with one and a resource from each; `module:seed Core` exits zero; `swagger:generate` writes `resources/swagger/Core-swagger.json` in the application and nothing under `vendor/`; `vendor/getlaraplate/laracore` is a real directory, not a link.

- [x] **Step 1: Write `checks.php`**, then run it against the development host, `php scripts/fresh-app/checks.php .`. Expected: only the two vendor-layout checks fail, the real directory and the Swagger location; every other check passes, which shows the checks read the right things.
- [x] **Step 2: Write `build.sh`.** Run `bash scripts/fresh-app/build.sh /tmp/claude-0/s/631140427623/scratchpad/fresh-app && php scripts/fresh-app/checks.php /tmp/claude-0/s/631140427623/scratchpad/fresh-app`. Expected: every check passes. Fix each failure in the task that owns its code, and name it here.
  - Found on 2026-12-22, Task 9: the panel was on with `laraplate.panel.enabled` false. coolsam/modules registers every provider under `app/Providers/Filament` of each enabled module (`ModulesServiceProvider::autoDiscoverPanels()`), so it registered `LaraplatePanelProvider` whatever the flag said, and would register it next to an application subclass named in `laraplate.panel.provider`. The provider moved to `Laraplate\Core\Filament\LaraplatePanelProvider` (`app/Filament/`), and `LaraplatePanelProviderTest` gained `it stays out of the folder Coolsam registers every module panel from`. Found by the `--panel-disabled` check; every other check passed on the first build.
  - Found on 2026-12-22 by the review of this task, Task 2: Laravel merges the `extra.laravel.dont-discover` of the root `composer.json` and of every installed package, but in the host Core is replaced, not installed, so Core's list was never read there and `DB2ServiceProvider` was discovered without `pdo_odbc` (`Db2RegistrationTest`). The host now lists `easi-power/laravel-db2` and `yajra/laravel-oci8`; `HostComposerManifestTest` checks it holds Core's list. In a consumer Core is an installed package, so its list already applies and `laraplate:install` prints nothing for it. `Db2ProviderBootTest` had assumed discovery: it now runs only with `pdo_odbc`, in the `db2` group. Kept out of discovery, the drivers register from `LaraplateBootstrapServiceProvider::registerDatabaseDrivers()`, called by that provider and by the host's early hook, before the module repository opens the default connection. Registered there, `Oci8ValidationServiceProvider` no longer replaces Illuminate's deferred `ValidationServiceProvider`, which rebinds `validation.presence` on the first `validator`; a container extender keeps `Oci8DatabasePresenceVerifier` (`DatabaseDriversTest`, `DatabaseDriversHookTest`).
  - Not failures, recorded for Task 18. The command is `laravel-swagger:generate`: Core extends mtrajano's command and keeps its name, so `swagger:generate` above means it. A non-interactive `composer require getlaraplate/laracore` stops until `wikimedia/composer-merge-plugin`, which `nwidart/laravel-modules` requires, is allowed or denied in `allow-plugins`, as `php-http/discovery` is. Under `APP_ENV=testing` the command refuses to overwrite a committed document, so `checks.php` runs it with `APP_ENV=local`.
- [x] **Step 3: Repeat** with `--own-user` in a second directory. Expected: PASS.
- [x] **Step 4: Write the workflows.** `fresh-app.yml` runs both scenarios on PHP 8.5 with the extension list and the `env` block of `db2-luw.yml`, `submodules: recursive`, and sqlite. `laravel.yml` moves to PHP 8.5, checks out submodules, and adds the `engines` matrix.
- [x] **Step 5: Validate** both workflows with `python3 -c 'import yaml,sys; [yaml.safe_load(open(f)) for f in sys.argv[1:]]' .github/workflows/fresh-app.yml .github/workflows/laravel.yml`. Expected: no error. The first green run on GitHub is reported to the maintainer, who pushes; it closes this task.
- [x] **Step 6: Commit** in the host: `ci: build a fresh application with the modules in vendor`.

### Task 18: Documentation

**Files:**
- Create: `Modules/Core/docs/INSTALLING_LARAPLATE.md` (operators), `Modules/Core/docs/rag/INSTALL_COMMAND_DEVELOPER.md` (developers)
- Modify: `Modules/Core/README.md` (install section, `TRUSTED_PROXIES`, the `laraplate.panel` keys), the host `README.md`, the README of each module (install through Composer, its requirements)
- Modify: `Modules/Core/docs/rag/MODULE_NAMESPACES_DEVELOPER.md` (vendor layout: names from `module.json`, the write guard, Swagger paths)
- Modify: `docs/rag/` entries of the host that describe installation

Content of `INSTALLING_LARAPLATE.md`: requirements; `composer config allow-plugins.php-http/discovery true` before the first `composer require`; `composer require getlaraplate/laracore`; `php artisan laraplate:install --pretend` first on an existing application; the options; the 21 global helper names Core loads, and the 6 of AI, with the redeclaration risk; the keys to copy into an existing `queue.php`, `cache.php`, `session.php` and `horizon.php`; the two `bootstrap/app.php` lines the command prints; the username backfill and its `-{id}` suffix; the drivers in `suggest`; that `laraplate` is the development host, not an install path.

- [x] **Step 1: Write the two documents and the README changes.**
- [x] **Step 2: Check** that each env var added or changed in this plan appears in the Core README: `grep -n 'TRUSTED_PROXIES\|laraplate.panel' Modules/Core/README.md`. Run `vendor/bin/pest tests/Unit/EnvExampleCoversConfigTest.php`. Expected: matches, PASS.
- [x] **Step 3: Close the plan.** Tick every box; add `## Delivery status (date)` with the Task 1 outcome, the audit decisions of Task 7, the Swagger refinement of Task 6, every divergence, and `**Documented in:** Modules/Core/docs/INSTALLING_LARAPLATE.md, Modules/Core/docs/rag/INSTALL_COMMAND_DEVELOPER.md`; set `status: completed`. Run `vendor/bin/pest tests/Unit/ClosedPlansPointToDocumentationTest.php`. Expected: no failure for this plan.
- [x] **Step 4: Run** the whole suite once, `vendor/bin/pest`, PHPStan and `composer test:type-coverage`. Expected: no failure over the baseline, PHPStan not above 1599, type coverage 100%.
- [x] **Step 5: Commit** in each repository: `docs(<module>): document installing into an application`.

## Delivery status (2026-12-22): shipped on branch `laraplate-as-package`, not merged or released

`getlaraplate/laracore` and the seven optional modules install into `vendor/getlaraplate/` of a Laravel 13 application, and `php artisan laraplate:install` sets them up. The development host keeps its submodule layout and its suite. Nothing is merged and nothing is released: one major release follows the whole "Laraplate as a package" work, after the maintainer confirms it.

**Documented in:** `Modules/Core/docs/INSTALLING_LARAPLATE.md`, `Modules/Core/docs/rag/INSTALL_COMMAND_DEVELOPER.md`, `Modules/Core/docs/rag/MODULE_NAMESPACES_DEVELOPER.md` (the vendor layout), `Modules/Core/docs/rag/MODULE.md` (usernames, the users migration record, the engine-portable writes), and the Core README (installation, `TRUSTED_PROXIES`, the `laraplate.panel` keys, the database engines).

Outcomes and decisions:

- Task 1, outcome B. The early providers are needed: the module activator reads the cache while Nwidart registers. `LaraplateBootstrapServiceProvider::register()` registers them in a consumer, where it is discovered before `nwidart/laravel-modules` because `installed.json` sorts `getlaraplate/laracore` first. No `BootstrapAppStep` was built. The development host cannot discover the provider (the packages are replaced by submodules), so it lists it in `bootstrap/providers.php` for its commands and keeps its `beforeBootstrapping(RegisterProviders::class, ...)` hook in `bootstrap/app.php`, which also calls `registerDatabaseDrivers()`.
- Task 6, the Swagger refinement. The spec moved module documents to the application's `resources/swagger/`. Instead the documents committed in the module repositories keep shipping and stay readable: `SwaggerDocumentPaths::read()` takes the application copy when it exists, else the shipped one, and only generation for a module under `vendor/` writes into the application. The development host keeps committing its documents in the modules. "Under `base_path('vendor')`" became "a `vendor` segment in the real path below the application root", so the fixture module under `tests/Stubs/VendorLayout/vendor/` is testable.
- Task 7, the audit decisions (the table under Task 7). `auth.php`, `filament.php`, `filesystems.php`, `mail.php` and `services.php` left the host. `modules.php`, `filament-modules.php` and `horizon.php` became install templates and the host keeps its own. The Oracle, Db2 and Redis connections became Core's `database.php`, and the host keeps its copy because the activator opens the default connection before Core's configuration is merged. `default_locale` and the `cache.duration` registry moved to Core; `cache.duration.short` stays 10, Core's value, the only value where Core won over a host file. The merge reads the application's value from its own `config/<key>.php`, so package defaults merged earlier (Fortify, Scout) do not beat module values. Effective host configuration changed only in `laraplate.panel` (new), `mail.mailers.{failover,roundrobin}.retry_after` (60) and the order of `auth.guards`.

Divergences from this plan:

- Task 8: Core has no trusted proxy default. `config/app.php` reads `env('TRUSTED_PROXIES')`, and unset, Core leaves `TrustProxies` to the application; the host's `.env.example` keeps `127.0.0.1,::1`.
- Task 10: the `hasTable` guards were not added to the rename migration: `StoredClassNameRewriter` already skips a missing table or column, and the test pins that. `down()` of the tokens migration drops only `allowed_cidrs`.
- Task 11: the username is set on `saving`, not `creating`, because `HasValidations` validates the required username in its own `creating` listener. The placeholder is replaced from a `created` listener the model registers before its traits boot. The integrate-users migration was also fixed for a non-empty SQLite `users` table. On Db2 a table with rows keeps `username` nullable.
- Task 14: the `--continue` child gets the terminal when the platform supports it, else `--no-interaction` with a notice. `ProcessRunner::run()` gained `$onOutput` (streaming) and `$tty`, and `PlatformFacts` gained `ttySupported()`. `ComposerModuleDependencies` reads a package's `composer.json` on disk before it asks Composer.
- Task 15: `ClearCachesStep` was added and runs before the route and migration steps. No keys are printed for an existing `config/laraplate.php`: the merge fills what it lacks. `DatabaseConnectionNotice` prints the Laraplate connections an application uses by default without declaring them.
- Task 16: the patcher merges the overlaps it can merge inside the shown diff (`$fillable` and `$hidden` into `#[Fillable]` and `#[Hidden]`, `$casts` and a single-return `casts()` into `[...parent::casts(), ...]`); any other overlap needs an interactive yes, and under `--patch-user` without interaction the run refuses with a non-zero status. `User::newFactory()` honours the subclass's `#[UseFactory]` and conventional factory. Route clashes are found by listing the routes before the scan is enabled and after the caches are cleared, because `route:list` keeps one route per method and URI. Core declares `nikic/php-parser` itself.
- Task 17: the panel provider moved to `Laraplate\Core\Filament\LaraplatePanelProvider`, because coolsam registers every provider under a module's `app/Providers/Filament` whatever the flag says; Task 9's file list points to the new path. Three Task 2 fixes: the host lists `easi-power/laravel-db2` and `yajra/laravel-oci8` in its own `dont-discover`; the drivers register early from `registerDatabaseDrivers()`; a container extender keeps the Oracle presence verifier. The command is `laravel-swagger:generate`, not `swagger:generate`.
- Task 18: the host's `docs/rag/` has no entry about installation, so none was changed; `docs/README.md` links the operator guide. The ERP CRM-dependency note lost in Task 3 is back in the new install wording.

Fixes of the final review (2026-12-22), where they change behaviour:

- Task 15: the install writes its module statuses into the `modules` table, before the caches when the table exists and again after the migrations, through the new `ModuleTableStep` and `ModuleDatabaseActivator::storeStatuses()`; Core and the chosen modules on, the other Laraplate modules off unless the statuses file had them on, the application's modules at their file value; the statuses cache is flushed. `syncModules()` seeds a row it lacks from `modules_statuses.json` when the file exists, no longer always active. An existing statuses file is shown as a diff before it is written.
- Task 15: `ApplicationConfigNotice` prints, for every application file that wins over one of Core's merged configs, the Laraplate keys it sets otherwise, and the keys of `resources/install/config/keys/{queue,cache,session}.php` the application sets otherwise or Laravel's default lacks. Only key names, `env()` calls and Laraplate's values are printed. This replaces the guide's host-value table and closes the Task 7 decision that the command prints those keys.
- Task 15: a run that cannot apply a `config/modules.php` change turning the scan on stops with a non-zero status. The printed `throttleWithRedis()` lines carry the `runningUnitTests()` guard.
- Task 11 and Task 13: `integrate_users_table` adds only the `users` columns that are missing and keeps a compatible existing one (the Fortify two-factor columns); the preflight refuses an existing column of an incompatible type. Usernames are cut to the 255 characters of the column.
- Task 16: the migrate question defaults to no when users get a username. An empty `$fillable`, a `$guarded` property and a `#[Guarded]` or `#[Unguarded]` attribute are overlaps that need a yes.
- Task 13: Core requires `composer-runtime-api`, `laravel/prompts` and `symfony/process`, AI requires `laravel/prompts`, with the constraints of `laravel/framework` ^13.
- Task 18: PHPStan reports 1597 errors (`vendor/bin/phpstan analyse`, the measure of the 1599 limit and of the review's 1617), with no baseline entry and no new ignore. `composer run check:debt -- --quiet` counts the baseline-held errors too and reports 3744.

Follow-up of the final review (2026-12-22), groups A to H and the residual wave, where it changes behaviour or diverges:

- Task 15 (group A): a later run of the install no longer overwrites live rows of the `modules` table. `ModuleDatabaseActivator::storeStatuses($statuses, $enabled)` switches Core and the chosen modules on, inserts the row a module on disk lacks with its file status, and leaves every other row alone. This replaces the rule of the final review fixes above, which wrote the file value of every other module back. A row a concurrent session wrote first keeps its status, unless the run switches that module on. The install never switches a module off, so deselecting a module does not disable it.
- Tasks 1 and 12 (group A, maintainer answer Q1): a database or Redis error while the activator checks the `modules` table still falls back to the statuses file, and the boot goes on. It is now reported once per process, with a `Log::warning` and the new event `Laraplate\Core\Events\ModuleActivatorFellBack`, dispatched after the boot; a listener that throws is logged by its class. The message has its credentials masked: passwords at any depth, DSN `password` and `pwd` pairs, URL user information. The old `Log::error` text `Error checking modules db activator` is gone. In the console, `LaraplateBootstrapServiceProvider` prints `LATE_NOTICE` when `nwidart/laravel-modules` registered before Redis or the cache. A pretend run describes a module still to be required as enabled once Composer has installed it.
- Task 11 (group B, ruling on Q2, residual wave): `down()` of the users migration drops only what `up()` added, read from the new record table `core_added_columns`: the claimed columns, a `required` mark for an application's nullable `username`, and a `migrated` marker row. Without a record it drops the explicit columns and keeps the soft delete, lock and validity columns, with a warning. Db2 now makes `username` NOT NULL too (`ALTER ... SET NOT NULL`, then a REORG on LUW, which commits mid-migration), which replaces the Task 11 divergence above. Each existing user's `valid_from` is its `created_at` on every engine, and an application's own `valid_from` keeps its values. The importer never derives a username from the email, the social login writes the nickname only on create and only when it is free, the placeholder is replaced by an UPDATE of the username alone, a derived username that a concurrent insert took is retried once with the placeholder (in a savepoint on PostgreSQL), and `User::newFactory()` honours a subclass's `$factory` property.
- Tasks 13 and 14 (group C1): the pgsql key is accepted by its sequence (`pg_get_serial_sequence()`); the users migration is looked for in the configured database path, also on a named connection; only database errors become an "unreachable" reason, carrying the driver message with the connection details masked; a `getlaraplate/*` requirement that is not a module stops the run before `composer require`; the line of an added module names the chain; a failed `composer require` prints its output once; a `JsonException` or a PHP warning stops the run with its message, and with its file and line under `-v`.
- Tasks 15 and 16 (group C2, residual wave): `route:clear` runs after `config:clear`, and `filament:assets` runs when the panel is enabled, a failure being a warning repeated when the run ends; a `scan` item that cannot be placed stops the run; a model already on Core's `User` gets an instruction per shared member, on every run; `config/auth.php` gets `env('AUTH_MODEL', \App\Models\User::class)`, and an `AUTH_MODEL` naming another class stops the run; the patcher removes the `@use` tags of the traits it drops and prunes group imports; a failed migrate prints its output once; pending migrations come from the exit code of `migrate:status --pending=1`; route clashes compare URIs without parameter names, read the route files without the route cache, and count every route that enabling Laraplate adds, so a clash with a Filament or Horizon route shows only on that run. `ProcessRunner::run()` gained `array $environment = []`.
- Tasks 2, 5 and 6 (group D): a panel plugin that needs constructor arguments is skipped with a warning; `SwaggerDocumentPaths::read()` mirrors `write()`, so a host module reads its own document; `make:translation` reads the class name the prompt returns; CMS, ERP, MES, SAO and Shop declare `spatie/laravel-permission`, and CMS and SAO `laravel/scout`, which their seeders import (no new package).
- Tasks 7 and 8 (group E): `VersionCounterLabelIndex` no longer needs ext-memcached for the other stores. The host `TrustedProxiesTest` and the duplicate Task 7 generator-path test were deleted with the maintainer's approval; Core's `ApplicationIntegrationTest` holds their cases.
- Task 17 (group F, ruling on Q5): the new `engines.yml` runs the `engines` group, a fresh application and the install on an existing database on MySQL 8.4, MariaDB 11.4, PostgreSQL 16 with PostGIS, SQL Server 2022 and Oracle 23 Free. `fresh-app.yml` gains the `existing-db` scenario (`host-database.sh`, `snapshot.php`, `build.sh --modules`, `checks.php --existing-db --modules`). `db2-luw.yml` runs on every push and pull request with the `db2` group, the `engines` group and a fresh application. Every workflow has a read-only token, a Composer cache, a timeout and a concurrency group; setup-php is pinned to 2.41.0; `checks.php` fails when the application does not boot.
- Engines (group H and the residual wave): Core installs and runs on SQL Server and Oracle. `InsertIfMissing` replaces `insertOrIgnore()` where the grammar has none; on SQL Server `is_deleted` is a persisted computed column, the live unique index a filtered index, and `HasInsertTrigger` reads `SCOPE_IDENTITY()`; `permission:refresh` compares the names in PHP, under the 2100-parameter limit, and keeps, for each guard, a name a case-insensitive collation matched; the Oracle embeddings trigger uses `UPDATING('embedding')`; `ORA_MAX_NAME_LEN` defaults to 128, so Oracle 12.2 or newer is required; the preflight accepts the Oracle `users.id`, `char(1)` and `date` that yajra creates; `HasSequenceColumn` covers the models with a `sequence` column (Core `Version`, two MES operation models); the BRIN and validity indexes are blueprint commands. MES gains integer casts and a `TimeOfDay` cast, SAO a `NonEmptyColumn` filter, for SQL Server and Oracle.
- Divergences: two maintainer tests changed and need the maintainer's ack, `OracleNativeColumnsMigrationTest` (the trigger Oracle refused) and SAO `RecurrenceCommentAggregatesTest` (queries counted case-insensitively). The Db2 `afterCommit` order inside a test transaction was left as it is, by ruling. The operator steps to move an application from the development host to a clean Laravel 13 application on the same database are in `Modules/Core/docs/INSTALLING_LARAPLATE.md`.

Open at delivery:

- No workflow of the host has run on GitHub. The repository shows no run of any workflow, `master` included: Actions looks disabled at the repository level, and the maintainer enables it (Settings, Actions, General). The first runs close the CI side of Task 17.
- `db2-luw.yml` no longer runs only on `master`: since the follow-up it triggers on every push and pull request, so the `db2` group can run before the merge. Db2 for LUW was later run locally on Db2 Community Edition 12.1, following that workflow: `migrate:fresh --seed`, the `db2` group (123 passed), a fresh application (7 of 7 checks) and the MES millisecond columns (TIMESTAMP(3)) pass; the run found three Db2 LUW defects, fixed with the maintainer's approval. In the fork (`swolley/laravel-db2`, merged into its `laraplate` branch at 89cd7c2): the LUW grammar reorganises a table after its columns are dropped, so a `down()` no longer leaves it reorg-pending, and the drivers resolve by driver, so connections declared at runtime (`BatchSeeder` async workers, `db:copy`'s `__copy_source`) work. In Core: the Db2 `is_deleted` triggers and validity indexes run in blueprint order, with or without a transaction, and `is_deleted` is set on the rows a table already holds; the forced second registration of the Db2 provider is gone. On Db2 LUW the `engines` group (77 passed) and the `db2` group (123 passed) are green, and a rollback of 199 migrations leaves no table reorg-pending. Core now needs the fork at 89cd7c2 or later. `MigrateUtilsDb2Test` and `CoreMigrationsDb2Test` pin the new Db2 statement order, which replaces the group H ruling and needs the maintainer's ack. Db2 for i is still proven only by reading the code, and Db2 LUW 11.5 was not measured.
- `laravel-tests` (`laravel.yml`) stays red on baselines outside this plan: the flaky CMS `TagGraphCacheTest`, 3 ERP and 3 AI failures, and the host `ClosedPlansPointToDocumentationTest`, which fails on `2026-12-14-crud-write-path-integrity.md`. It cannot be a required check until they are cleared.
- The engine proofs are local only: the `engines` group, a fresh application and the install on an existing database pass on SQLite, MySQL 8.4, MariaDB 11.4, PostgreSQL 16, SQL Server 2022 and Oracle 23 Free.
- MES millisecond columns on Oracle, closed after delivery with the maintainer's input: on Oracle a `dateTime` with a precision is `TIMESTAMP(p)` through Core's `OracleSchemaGrammar`, the session timestamp format carries milliseconds (`FF3`), and the install warns when MES runs on an Oracle session format without them. Raw reads of TIMESTAMP(0) columns now print `.000` on Oracle; Eloquent reads are unchanged. Described in `Modules/Core/docs/rag/MODULE.md` and `Modules/Core/docs/INSTALLING_LARAPLATE.md`.
- Backlog for the maintainer: more uncast MES integer keys on SQL Server (`company_id`); the new SAO and MES engine tests are not in the `engines` group; the `DB_SERVER_VERSION` default `11g`; the stale content-hash of the host `composer.lock` (`composer update --lock`); `scripts/version.sh` does not move the `getlaraplate/*` constraints between modules; the host manifest scan misses class names inside strings.
