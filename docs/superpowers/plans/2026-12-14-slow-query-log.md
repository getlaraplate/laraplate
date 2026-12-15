---
status: open
module: core
created_on: 2026-12-14
---
# Slow Query Log Implementation Plan

> **For agentic workers:** execute task by task. Steps use checkbox (`- [ ]`) syntax; tick each step when it is done, in the same work block (`.ai/rules/plans.md`). A step deliberately not done is `- [-]` with its reason.

**Goal:** A query slower than a configured threshold is logged with its SQL, a fingerprint of its shape, its elapsed time and where it came from, and never with its bindings.

**Architecture:** One final class in Core's `Logging` namespace handles `QueryExecuted`. `CoreServiceProvider` registers it only when the log is enabled, so a disabled log costs nothing. The channel is declared in Core's own `config/logging.php`, next to `gelf`.

**Tech Stack:** PHP 8.5, Laravel 13, Pest. Module: `Core`.

**Spec:** `docs/superpowers/specs/2026-12-14-slow-query-log-design.md`.

## Global Constraints

- Every PHP file starts with `declare(strict_types=1);`; explicit types, closure parameters included; braces on every control structure; `final`, `readonly` where siblings are; type coverage stays at 100% (`composer test:type-coverage`), never widened to `mixed`.
- Spec values: threshold `core.slow_query_log.threshold_ms` default `500`; switch `core.slow_query_log.enabled`; channel `slow_queries`. **No bindings, ever**: the SQL keeps its `?` placeholders and the binding count is logged instead.
- The handler never throws: a failing log write is swallowed and reported once per process.
- No database storage, no dashboard, no sampling in v1.
- Config lives in `Modules/Core/config/config.php` (key `core`); `.env` variables are documented in the Core README in the existing style. No `env()` outside config files.
- Tests first, seen red for the right reason. Tests run with `php artisan test --compact <path>` from `laraplate/`, never with a cached config. Pint on explicit files: `vendor/bin/pint --format agent <files>`.
- Commits in `Modules/Core` (its own repository). Branch and pull request, never a direct commit to `master`; the maintainer merges. No `Co-Authored-By` line. Submodule pointers of the stack root are left to the maintainer.

## Review Focus

1. A query that contains a secret or a personal value in its bindings must leave no trace of it in the log line, the context or the exception path.
2. A log channel that fails (unwritable path) must not break the request or the command that issued the query.
3. A query exactly at the threshold is not logged; one over it is.
4. Queries run inside the logger's own write (a database log channel) must not recurse.
5. A console command and a queued job have no route: the origin must still be named.
6. The same query shape run with other values, or an `in` list of another length, must give the same fingerprint; a different shape must give another. The fingerprint is a hash and carries no value.

---

### Task 1: Configuration and channel

**Files:**
- Modify: `Modules/Core/config/config.php`, `Modules/Core/config/logging.php`
- Test: `Modules/Core/tests/Unit/Logging/SlowQueryLogConfigTest.php`

**Interfaces:**
- Produces: `config('core.slow_query_log.enabled'): bool`, `config('core.slow_query_log.threshold_ms'): int`, the log channel `slow_queries`.

- [ ] **Step 1: Failing test** `it('declares the slow query log defaults and its channel')`: `enabled` is `false`, `threshold_ms` is `500`, `config('logging.channels.slow_queries.driver')` is `daily`.
- [ ] **Step 2: Run it and see it fail.** Run: `php artisan test --compact Modules/Core/tests/Unit/Logging/SlowQueryLogConfigTest.php`. Expected: FAIL.
- [ ] **Step 3: Add the `slow_query_log` block** to `Modules/Core/config/config.php` (`enabled` from `SLOW_QUERY_LOG_ENABLED`, `threshold_ms` from `SLOW_QUERY_LOG_THRESHOLD_MS`, both cast) with a PHPDoc line each, and the `slow_queries` daily channel (`storage_path('logs/slow-queries.log')`, 14 days) in `Modules/Core/config/logging.php`.
- [ ] **Step 4: Confirm the channel is merged** into the application's logging config the way `gelf` is. If `config('logging.channels.slow_queries')` is empty in the test, register the channel in `CoreServiceProvider::register()` with `config()->set()` and say so here.
- [ ] **Step 5: Run the test and see it pass.** Same command. Expected: PASS.

### Task 2: The handler

**Files:**
- Create: `Modules/Core/app/Logging/SlowQueryLogger.php`
- Test: `Modules/Core/tests/Feature/Logging/SlowQueryLoggerTest.php`

**Interfaces:**
- Consumes: Task 1 config and channel.
- Produces: `SlowQueryLogger::handle(Illuminate\Database\Events\QueryExecuted $event): void`.

- [ ] **Step 1: Failing tests**, against a faked channel (`Log::shouldReceive('channel')->with('slow_queries')`), each fed a real `QueryExecuted` built from a connection:
  - `it('logs a query over the threshold with its placeholders and binding count')`: the context holds `connection`, `time_ms`, `sql` with `?`, `fingerprint` and `binding_count`; no key or value holds the binding.
  - `it('never puts a binding value in the log')`: bindings `['secret@example.test', '4111']`; the serialized context and message contain neither.
  - `it('ignores a query at or under the threshold')`: `time` equal to `threshold_ms` logs nothing.
  - `it('names the route for an http request and the command for a console one')`: `origin` is the route name under a request with a named route, the artisan command name under the console, and `queue` for a queued job.
  - `it('gives one fingerprint to one query shape and another to a different one')`: `select * from users where id in (?, ?) and name = 'a'` and `select * from users where id in (?) and name = 'bb'` share it, whitespace and case included; `select * from posts where id in (?)` does not; the fingerprint is 16 hex characters and never contains a literal of the query.
  - `it('swallows a failing channel and reports it once')`: the channel throws; `handle()` does not; a second failure does not report again.
  - `it('does not log the queries its own write issues')`: a re-entrant call while `handle()` runs returns at once.
- [ ] **Step 2: Run them and see them fail.** Expected: FAIL, class not found.
- [ ] **Step 3: Implement `SlowQueryLogger`** as `final` with `handle(QueryExecuted $event): void`: compare `$event->time` (milliseconds) with the threshold, log `warning` to the channel, derive `fingerprint` as the first 16 hex characters of a SHA-256 over the normalised SQL (rules in the spec), keep a re-entrancy guard and a once-per-process failure flag in static properties. The origin comes from `request()->route()?->getName()`, else the console command name when `app()->runningInConsole()`, else `queue`. The issuing model is not in the event and is left out (the spec says "when known").
- [ ] **Step 4: Run them and see them pass.** Expected: PASS.
- [ ] **Step 5: Commit** in `Modules/Core`: `feat(core): log the queries slower than a threshold, without their bindings`.

### Task 3: Registration

**Files:**
- Modify: `Modules/Core/app/Providers/CoreServiceProvider.php`
- Test: `Modules/Core/tests/Feature/Logging/SlowQueryLogRegistrationTest.php`

**Interfaces:**
- Consumes: `SlowQueryLogger::handle()`.

- [ ] **Step 1: Failing tests:** `it('registers no listener while the log is disabled')` (the dispatcher has no listener for `QueryExecuted` from Core) and `it('logs a real slow query end to end when enabled')` (enable, threshold `0`, run a query through the model connection, the faked channel receives it).
- [ ] **Step 2: Run and see them fail.** Expected: FAIL.
- [ ] **Step 3: In `CoreServiceProvider::boot()`** register `SlowQueryLogger::handle` with `Event::listen(QueryExecuted::class, ...)` only when `config('core.slow_query_log.enabled')` is true. A queued or long-lived worker reads the switch once at boot; the Core README says a change needs a restart.
- [ ] **Step 4: Run Tasks 1 to 3 tests, the Core `Logging` and `Performance` tests and `composer test:type-coverage`.** Expected: PASS, 100%.
- [ ] **Step 5: Pint on the touched files, commit** `feat(core): register the slow query log when it is enabled`.

### Task 4: Documentation and close

**Files:**
- Modify: `Modules/Core/README.md`, `Modules/Core/docs/rag/MODULE.md`, this plan

- [ ] **Step 1: Document** the two env variables in the Core README in the existing style, and the log behaviour (SQL with placeholders, fingerprint, binding count, origin, restart after a change of the switch) in `docs/rag/MODULE.md`.
- [ ] **Step 2: Close the plan.** Add `## Delivery status (date): ...` with every divergence (the issuing model is not logged), the `**Documented in:**` line, set `status: completed` in the front matter, resolve every box.
- [ ] **Step 3: Ask the maintainer about a release** after the pull request is merged, reading the last tag and `scripts/version.sh core --dry-run` from the stack root first. Never release without a go-ahead.
