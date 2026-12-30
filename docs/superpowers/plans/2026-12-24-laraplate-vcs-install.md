---
status: completed
module: core, cms, ai, erp, mes, sao, shop, crm
---
# Laraplate installable from its Git repositories. Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Goal:** An external Laravel 13 application installs Laraplate from the public GitHub repositories, without Packagist: it adds the repositories, runs `composer require getlaraplate/laracore` and `php artisan laraplate:install`, and gets the released package layout, not the old `Modules\` namespace.

**Architecture:** Phase 3 made the modules Composer packages and proved them through path repositories only (`scripts/fresh-app/build.sh`). Three gaps keep a real application out: no module is on Packagist, Composer reads `repositories` only from the root project, and the last tags (`laracore` v2.13.0 and the others) predate the package layout, so a VCS repository resolves the old code. This plan makes the install say which repositories to add when Composer cannot find a module, raises the inter-module constraints to the new majors, cuts the major releases with `scripts/version.sh`, documents the repositories block, and adds a CI job that installs from GitHub instead of from paths.

**Tech Stack:** PHP 8.5, Laravel 13, Pest 5, Composer 2.11, Symfony Process, git-cliff (release tool of the stack), GitHub Actions. Repositories: `laraplate`, `laracore`, `laraai`, `laracms`, `laracrm`, `laraerp`, `larames`, `larasao`, `larashop`, and `laraplate-stack` for the release tool.

**Spec:** `../docs/superpowers/specs/2026-12-19-laraplate-as-package-design.md` at the stack root: decision 4 ("The `composer.json` files": Composer ignores a dependency's `repositories`), decision 6 (`laraplate:install`), 9 ("Testing"), "Phasing" and "Releases". This plan follows phase 3 (`2026-12-21-laraplate-bootstrap-package.md`) and comes before phase 4 (starter kit, Packagist).

## Global Constraints

- Work on branch `claude/dazzling-galileo-rygyfn` in each repository it touches, merged to `master` through a pull request. `master` has a rule that changes go through a pull request: no direct push to `master`, except the release commits and tags of Task 3 if the maintainer allows them (open decision 2).
- Packagist stays out of scope: publishing there is a maintainer step of phase 4, after the legal review of phase 1.
- Repository URL of a module: `https://github.com/<package>`, the package name and the repository name are the same (`getlaraplate/larames` lives at `https://github.com/getlaraplate/larames`). No other URL is hard-coded.
- New major versions (from the tags and the `refactor!:` namespace move in every repository): Core v3.0.0, AI v5.0.0, CMS v2.0.0, CRM v2.0.0, ERP v4.0.0, MES v2.0.0, SAO v2.0.0, Shop v0.3.0 (under 1.0 a breaking change is a minor), laraplate v2.0.0. Task 3 confirms each with `scripts/version.sh <target> --dry-run` before cutting it.
- Versions, changelogs and tags come only from `scripts/version.sh`. No `version` field, `CHANGELOG.md` or tag by hand. No release without the maintainer's go-ahead.
- No new project dependency. git-cliff is installed only on the machine that runs the release, pinned, outside every repository.
- Every PHP file: `declare(strict_types=1);`, explicit types, braces, `#[Override]` on overrides, `final` and `readonly` as the sibling files use them. Type coverage stays at 100% (`composer test:type-coverage`), PHPStan `file_errors` stays at or under the baseline (1597).
- Tests first. Narrow runs from `laraplate/`: `vendor/bin/pest <path>`. Before each commit: `vendor/bin/pint --dirty --format agent`. Run Composer with plugins enabled (`COMPOSER_ALLOW_SUPERUSER=1` when it runs as root), or the merge plugin is skipped and the module dependencies drop out of the lock.
- Docs in English, chat in Italian.

## Open decisions for the maintainer

Both settled on 2026-12-24: the releases go out under the plain AGPL, the permission follows in a later release; the release commits are pushed to `master` directly.

1. **Release before the legal review.** The spec ("Releases", decision 1) ships the major release that carries the rename together with the licence permission, after the review. The maintainer asked on 2026-12-24 to publish the releases now. Task 3 runs only after the maintainer confirms that the releases go out under the plain AGPL, and that the permission follows in a later release. If not confirmed, Task 3 is dropped (`- [-]`) and Task 4 documents `dev-master` with `minimum-stability: dev` instead of tags.
2. **Release pushes.** `scripts/version.sh` commits the version and the changelog on `master` and pushes them with the tag. Either the maintainer allows these pushes past the pull-request rule, or the tool runs with `--no-push` and each release commit goes through a pull request merged with a merge commit, then the tag is pushed.

## Review Focus

1. An application requires `getlaraplate/laracore` from its repository and picks MES at the prompt, without the ERP and CRM repositories. Expected: the install stops before `composer require`, names the missing packages, and prints one `composer config repositories...` line for every module of the catalog that is not installed. Pinned in Task 1.
2. `composer show` fails for another reason (no network, authentication). Expected: the original Composer error, and no claim that a repository is missing. Pinned in Task 1.
3. A module released with a constraint on the old major of the module it requires, for example CMS v2.0.0 still requiring `getlaraplate/laracore ^2.0`. Expected: impossible, because the constraints move before the releases. Pinned in Task 2 by the host's manifest test.
4. An application with `minimum-stability: stable` resolves the new tags and nothing older. Expected: `composer require getlaraplate/laracore:^3.0` installs v3.0.0. Pinned in Task 5 by the VCS job.
5. The documented repositories block misses a module a chosen module needs. Expected: the block lists the eight modules and the Db2 fork, and the table says which ones each module needs. Pinned in Task 4 by a test that derives the table from the manifests.

---

### Task 1: The install names the repositories to add

**Files:**
- Create: `Modules/Core/app/Install/ModuleRepositories.php`
- Create: `Modules/Core/app/Install/PackageNotFound.php`
- Modify: `Modules/Core/app/Install/ComposerModuleDependencies.php`
- Modify: `Modules/Core/app/Install/Console/InstallCommand.php`
- Modify: `Modules/Core/docs/rag/INSTALL_COMMAND_DEVELOPER.md` ("Known behaviours")
- Test: `Modules/Core/tests/Unit/Install/ModuleRepositoriesTest.php`, `Modules/Core/tests/Feature/Install/InstallCommandTest.php`

**Interfaces:**
- Produces: `final readonly class ModuleRepositories` with `public function url(string $package): string` (`https://github.com/<package>`) and `public function configCommands(array $packages): array` (`list<string>`, one `composer config repositories.<short name> vcs <url>` per package, in the order given; the short name comes from `ModuleCatalog::shortName()`).
- Produces: `final class PackageNotFound extends RuntimeException` with `public readonly string $package`.
- Consumes: `ModuleCatalog`, `LocalPackages`, `ProcessRunner`.

- [x] **Step 1: Measure what Composer 2.11 prints** for `composer show --all --format=json getlaraplate/larames` in an application with no repository for it: exit code, stream and text. Pin the text as a fixture in the test, not in the code. Composer 2.11.4: exit 1, stderr, `Package "getlaraplate/larames" not found.`; offline it prints the same line after `https://repo.packagist.org could not be fully loaded`, so that second sentence is what tells a missing repository from a network failure.
- [x] **Step 2: Write the failing tests.** The two `InstallCommandTest` cases live in `ModuleChoiceTest.php`, next to the other cases that run the real `ComposerModuleDependencies` (`InstallCommandTest` fakes the dependencies). The "other reason" case has a download failure and the offline output.
  - `ModuleRepositoriesTest`: `url('getlaraplate/larames')` is `https://github.com/getlaraplate/larames`; `configCommands(['getlaraplate/larames', 'getlaraplate/laraerp'])` is `['composer config repositories.larames vcs https://github.com/getlaraplate/larames', 'composer config repositories.laraerp vcs https://github.com/getlaraplate/laraerp']`; a package outside the catalog throws `InvalidArgumentException`.
  - `InstallCommandTest`, "names the repositories to add when Composer cannot find a chosen module": the fake runner answers `composer show` for `getlaraplate/larames` with the fixture of Step 1. Expected: exit 1, the output names `getlaraplate/larames`, contains one `composer config repositories.` line for every catalog module that `LocalPackages` does not find, and the runner never received `composer require`.
  - `InstallCommandTest`, "keeps Composer's own error when show fails for another reason": the fake runner fails with `Failed to download` text. Expected: exit 1, Composer's text is printed, no `composer config repositories.` line.
- [x] **Step 3: Run them:** `vendor/bin/pest Modules/Core/tests/Unit/Install/ModuleRepositoriesTest.php Modules/Core/tests/Feature/Install/InstallCommandTest.php`. Expected: the new cases fail. The two "keeps Composer's own error" cases passed already: they guard the new detection, not the old behaviour.
- [x] **Step 4: Implement.** `ComposerModuleDependencies::requires()` throws `PackageNotFound` when `composer show` fails with the not-found text of Step 1, and keeps its `RuntimeException` otherwise. `InstallCommand` catches `PackageNotFound` where it resolves the requirements and prints: `Composer cannot find <package>. Laraplate's modules are not on Packagist yet: add their repositories, then run the install again:` followed by the commands, and stops with `FAILURE`.
- [x] **Step 5: Run the tests again,** then the whole `Modules/Core/tests/Feature/Install` folder. Expected: PASS.
- [x] **Step 6: Document** the behaviour in `INSTALL_COMMAND_DEVELOPER.md`, "Known behaviours".
- [x] **Step 7: Gates and commit** in Core: Pint, `composer test:type-coverage`, PHPStan. Message: `feat(core): name the module repositories to add when Composer cannot find a module`. Core a586f61a, laracore#129; type coverage 100%, PHPStan clean on `Modules/Core/app/Install`.

### Task 2: Inter-module constraints on the new majors

**Files:**
- Modify: `Modules/{AI,CMS,CRM,ERP,MES,SAO,Shop}/composer.json` (`require`)
- Test: `tests/Unit/ModuleManifestsAgreeTest.php` (already pins the constraints against the version checked out beside each module)

**Interfaces:**
- Produces: the constraints Task 3 releases: `getlaraplate/laracore` `^3.0`, `getlaraplate/laracrm` `^2.0`, `getlaraplate/laracms` `^2.0`, `getlaraplate/laraerp` `^4.0`, `getlaraplate/larasao` `^2.0`, wherever a module requires them today.

- [x] **Step 1: List every `getlaraplate/*` requirement** of the seven modules (`grep -n '"getlaraplate/' Modules/*/composer.json`) and write the new constraint next to each in the module's pull request description.
- [x] **Step 2: Change the constraints,** one commit per module: `build(<module>): require the new majors of the Laraplate modules`. Leave the `version` fields alone. Done as `build: require the new majors of the Laraplate modules`, without the module scope.
- [x] **Step 3: Accept that `ModuleManifestsAgreeTest` turns red on a host checkout of the module `master` branches** until Task 3 moves the versions: its "constrains each module requirement to the version checked out beside it" case reads the `version` fields. Run it after Task 3. Expected then: PASS. Ran after Task 3: 8 passed.
- [x] **Step 4: Pull request per module** to `master`, merged with a merge commit, all seven before Task 3 starts. laraai#47, laracms#51, laracrm#12, laraerp#17, larames#18, larasao#25, larashop#21, merged on 2026-12-26.

### Task 3: The major releases

Runs only after open decisions 1 and 2 are settled.

**Files:**
- Modify (through `scripts/version.sh` only): `version` and `CHANGELOG.md` of Core, AI, CMS, CRM, ERP, MES, SAO, Shop and `laraplate`; tags `v<version>`.

**Interfaces:**
- Consumes: Task 2's constraints on every module `master`.
- Produces: the tags Task 4 documents and Task 5 installs.

- [x] **Step 1: Prepare the release machine:** the stack checkout with its `laraplate` submodule and the module submodules initialised on `master`, clean trees, git-cliff installed at a pinned release, `jq`. git-cliff 2.14.2. The stack's `laraplate` folder is an empty submodule, so `version.sh` ran with `VERSION_ROOT_DIR` on a folder linking to the host checkout; the host clone was unshallowed first, or its changelog would have been cut.
- [x] **Step 2: Dry run:** `scripts/version.sh --all --dry-run` from the stack root. Expected: the order Core, AI, CMS, CRM, ERP, MES, SAO, Shop, laraplate, and the versions of the Global Constraints. Read the `FEAT/FIX/!` and `NO-PR` columns; a different level stops the task until the maintainer rules. Every level as expected but Shop, inferred v1.0.0 and set to v0.3.0 by the maintainer.
- [x] **Step 3: Release** with `scripts/version.sh --all` (or with `--no-push` and pull requests, per decision 2). Never pass a level unless the dry run inferred a wrong one, and then say why. The first run released Core and stopped: its release commit reached `master`, and the session's proxy refused the tag push and the tag API (HTTP 403). The rest ran with `--no-push`; the release commits were pushed to `master` directly (decision 2) and the maintainer created the nine annotated tags locally on 2026-12-28. Core counted as already released, so its pointer was committed by hand as `feat(modules)!: bump Core v3.0.0`; `version.sh` committed the other seven. The app release changed the `version` in `composer.json`, so a following commit refreshes the `content-hash` of `composer.lock`, with no package change. The rebuilt changelogs of Core and ERP drop the headings of v1.58.8 and v1.14.8, versions that never had a tag; their entries stay.
- [x] **Step 4: Check** on GitHub that each repository has its tag on a commit of `master`, and that the host pointers on `master` reach the released module commits. Run `tests/Unit/ModuleManifestsAgreeTest.php`. Expected: PASS. Each tag on its release commit; host pointers on `master` at the released commits.

### Task 4: The repositories block in the install guide

**Files:**
- Modify: `Modules/Core/docs/INSTALLING_LARAPLATE.md` ("Before the first `composer require`" and the package table)
- Modify: `README.md` of the host (install section), if it still shows `git clone --recurse-submodules` as the way to install
- Test: `tests/Unit/InstallGuideRepositoriesTest.php`

**Interfaces:**
- Consumes: `Tests\Support\ModuleManifests` (the eight manifests), Task 1's command format, Task 3's tags.

- [x] **Step 1: Write the failing test** `InstallGuideRepositoriesTest`: the guide contains a `composer config repositories.<short> vcs https://github.com/<package>` line for each of the eight packages and the `swolley/laravel-db2` fork entry; its table gives, for each module, the packages it needs, computed from the manifests' `require` closure (MES: `larames`, `laraerp`, `laracrm`, `laracore`).
- [x] **Step 2: Run it.** Expected: FAIL.
- [x] **Step 3: Write the section.** The commands to copy, the table, and the stability: with the tags of Task 3, `minimum-stability` stays `stable`; without them (decision 1 not confirmed), `"minimum-stability": "dev", "prefer-stable": true` and `dev-master`. Say that the list goes away once the packages are on Packagist (phase 4).
- [x] **Step 4: Run the test.** Expected: PASS. Commit in Core and in the host: `docs(core): list the repositories an application adds before it requires Laraplate`. The README already gave `laraplate:install` as the way in, not `git clone`; it now has the `laracore` repository line. Tags exist, so the guide keeps `minimum-stability` at `stable`.

### Task 5: CI installs from GitHub

**Files:**
- Modify: `scripts/fresh-app/build.sh` (option `--from=vcs`)
- Modify: `scripts/fresh-app/support.php` if the repository JSON is built there
- Modify: `.github/workflows/fresh-app.yml` (job `fresh-app-vcs`)
- Test: `tests/Unit/FreshAppBuildScriptTest.php`, `tests/Unit/CiWorkflowsTest.php`

**Interfaces:**
- Consumes: Task 1's `https://github.com/<package>` rule, Task 3's tags.
- Produces: `build.sh <target-dir> --from=vcs`: one `vcs` repository per module of the catalog instead of the path repositories, each module required at `^<major of its released version>`; every other option as today.

- [x] **Step 1: Write the failing tests.** `FreshAppBuildScriptTest`, "adds a vcs repository per module and requires the released majors with --from=vcs": the script adds `https://github.com/getlaraplate/<package>` with type `vcs` for the eight packages, no path repository, and requires `getlaraplate/laracore:^3`. `CiWorkflowsTest`, "installs from GitHub outside pull requests": `fresh-app.yml` has a `fresh-app-vcs` job, skipped on `pull_request`, that runs `build.sh` with `--from=vcs` and then `checks.php --all`. The existing "runs every workflow on a push to any branch and on every pull request" case stays green: the workflow triggers do not change, only the job is skipped.
- [x] **Step 2: Run them.** Expected: FAIL.
- [x] **Step 3: Implement** the option and the job. The job runs on push to `master`. Ruling: no weekly schedule and no `workflow_dispatch`: Step 1 and `CiWorkflowsTest` pin the triggers of every workflow to `push` and `pull_request`, so the job is skipped by an `if` on the event and the branch instead. The cost is that a tag that breaks the install shows only on the next push to `master`. The shared `env` block moved from the job to the workflow, to serve both jobs. The constraint is read from the `version` of each checked-out module (`^5`, `^0.3` under 1.0), so the job installs what the checkout says was released.
- [x] **Step 4: Prove it locally:** `bash scripts/fresh-app/build.sh <scratch dir> --from=vcs` then `php scripts/fresh-app/checks.php <scratch dir> --all`. Expected: 7 of 7 checks, and `composer show getlaraplate/laracore` in the application reports v3.0.0 from `https://github.com/getlaraplate/laracore`. Done on 2026-12-30: 7 of 7 checks, `composer show` reports v3.2.0 (the latest tag by then) from that repository. The first run stopped at `composer require` with "GitHub API limit (60 calls/hr) is exhausted": the `vcs` lines of Tasks 1 and 4 now add `"no-api": true` (laracore#132), and `build.sh --from=vcs` does the same.
- [x] **Step 5: Commit** in the host: `ci: install Laraplate from its GitHub repositories in a fresh application`.

### Task 6: Close the plan

- [x] **Step 1:** Tick every box, or mark it `- [-]` with its reason.
- [x] **Step 2:** Add `## Delivery status (<date>)` with the releases cut, the decisions taken and a `**Documented in:**` line naming `Modules/Core/docs/INSTALLING_LARAPLATE.md` and `Modules/Core/docs/rag/INSTALL_COMMAND_DEVELOPER.md`; set `status: completed`.
- [x] **Step 3:** Run `tests/Unit/ClosedPlansPointToDocumentationTest.php` and `php scripts/plan-status.php`. Expected: the plan reads as completed.

## Delivery status (2026-12-30): shipped and merged

An external Laravel 13 application installs Laraplate from the GitHub repositories, without Packagist: it adds the repositories, runs `composer require getlaraplate/laracore` and `php artisan laraplate:install`. A fresh application built that way from the released tags passed `scripts/fresh-app/checks.php --all` (7 of 7) on 2026-12-30, with Core v3.2.0.

**Documented in:** `Modules/Core/docs/INSTALLING_LARAPLATE.md` ("The repositories to add"), `Modules/Core/docs/rag/INSTALL_COMMAND_DEVELOPER.md` ("Known behaviours"), and the install section of the host `README.md`.

What was delivered, by task:

- Task 1: the install stops before `composer require` when Composer cannot find a chosen module, names it and prints the `composer config` lines for the catalog packages that are not installed (laracore#129, laraplate#149). A "not found" that comes with "could not be fully loaded" (Composer offline) keeps Composer's own error.
- Task 2: the inter-module constraints moved to the new majors before the releases (laraai#47, laracms#51, laracrm#12, laraerp#17, larames#18, larasao#25, larashop#21).
- Task 3: the major releases went out on 2026-12-28: Core v3.0.0, AI v5.0.0, CMS v2.0.0, CRM v2.0.0, ERP v4.0.0, MES v2.0.0, SAO v2.0.0, Shop v0.3.0, laraplate v2.0.0. Later releases do not follow this plan: since 2026-12-29 module tags come from Actions after a release pull request, and the host is not versioned (Core's version is Laraplate's).
- Task 4: the guide lists the repositories, a table of what each module needs derived from the manifests, the stability and the Packagist note (laracore#131, laraplate#151).
- Task 5: `build.sh --from=vcs` and the job `fresh-app-vcs` (laraplate#152).

Decisions and divergences:

- Open decision 1 (releases under the plain AGPL, the permission in a later release) and 2 (release commits pushed to `master` directly) were settled on 2026-12-24 and applied in Task 3. Decision 2 no longer describes the release flow.
- The repositories are added with `"no-api": true`, not with `composer config repositories.<name> vcs <url>` as the plan wrote. Without it Composer asks the GitHub API for every tag and stops at the 60 calls an hour an unauthenticated client has: found by the first run of Task 5's proof, fixed in laracore#132 and in `build.sh`.
- The two install cases of Task 1 sit in `ModuleChoiceTest.php`, next to the other cases that run the real `ComposerModuleDependencies`.
- `fresh-app-vcs` runs only on a push to `master`, with no weekly schedule and no `workflow_dispatch`: `CiWorkflowsTest` pins the triggers of every workflow to `push` and `pull_request`. A tag that breaks the install shows only at the next push to `master`.
- Task 5's proof expected v3.0.0 from `composer show`; the latest tag was v3.2.0.
- Not done, and not part of this plan: publishing on Packagist (phase 4, after the legal review). The repositories section of the guide and the lines of the install command go away then.
