---
status: completed
created_on: 2026-12-10
module: core, cms, ai, crm, erp, mes, sao, shop
---
# Enterprise Performance Hardening Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax. Tick each step when it is done, in the same work block. A step dropped on purpose is `- [-]` with its reason on the same line.

**Goal:** Close the eight flow-breaking bugs and the fourteen cross-cutting hotspots the 2026-12-10 performance audit found, so the application holds enterprise volumes (millions of rows, concurrent writers, long-running workers) without changing business behavior.

**Architecture:** Platform layers every module shares go first (queues, limiters, session, boot, search write path), then the bounded-read rules (selects, CRUD caps, reports), then indexes, then the asynchronous and concurrency fixes, then the module pipelines. Every code task carries a behavior test and a measurement under the acceptance gates of `2026-07-13-global-performance-optimization.md`; a change that alters business output is reverted and its test kept as a failing investigation artifact.

**Tech Stack:** PHP 8.5, Laravel 13, Filament 5, Livewire 4, Horizon 5, Scout, Pest, SQLite test database, PostgreSQL in development.

**Spec:** `docs/superpowers/specs/2026-12-10-enterprise-performance-audit-design.md` (findings, verification status, themes T1-T14, priorities, discards).

## Delivery status (2026-12-10): shipped, Task 43 deferred

**Documented in:** `Modules/Core/README.md`, `Modules/Core/docs/CRUD_SYSTEM.md`, `Modules/Core/docs/rag/MODULE.md`, `Modules/Core/docs/rag/API_ACCESS_CONTROL.md`, `Modules/Core/docs/rag/PERFORMANCE_TOOLKIT.md`, `Modules/CMS/README.md`, `Modules/CMS/docs/rag/MODULE.md`, `Modules/AI/README.md`, `Modules/AI/docs/ARCHITECTURE.md`, `Modules/AI/docs/SEARCH_AND_TRANSLATION.md`, `Modules/AI/docs/rag/MODULE.md`, `Modules/AI/docs/rag/ASSISTANT_DATA_TOOLS_USER.md`, `Modules/AI/docs/rag/ASSISTANT_WIDGETS_DEVELOPER.md`, `Modules/CRM/docs/rag/MODULE.md`, `Modules/CRM/docs/rag/GLOSSARY.md`, `Modules/ERP/README.md`, `Modules/ERP/docs/ERP_GUIDA_SEMPLICE.md`, `Modules/ERP/docs/rag/MODULE.md`, `Modules/MES/README.md`, `Modules/MES/docs/MACHINE_CONNECTIVITY.md`, `Modules/MES/docs/rag/MODULE.md`, `Modules/SAO/README.md`, `Modules/SAO/docs/rag/MODULE.md`, `Modules/SAO/docs/rag/DRIVERS_USER.md`, `Modules/SAO/docs/rag/GLOSSARY.md`, root `.env.example`.

Tests: every task ran its focused test files and touched folders, each new test seen failing first; the full suite is left to CI by the user's instruction. Pint passes on every PHP file the branch adds or modifies. The type-coverage gate could not run: `pest-plugin-type-coverage` calls PHPStan's `RuleErrorTransformer::transform()` with four arguments and the installed PHPStan 2.4.0 needs five (`ArgumentCountError`), on master too; fixing it is a dependency change. New closures and signatures are typed by hand, no `mixed` added. Known failures not caused by the branch: AI `RefreshAiModelsCommandTest`, Core `CrudResponseCache*` (needs memcached).

Upgrade notes: an existing `.env` keeps its old `REDIS_QUEUE_RETRY_AFTER`; set it to `1000` (a worker now logs a warning when it is not above the longest Horizon timeout). AI: the conversation detail returns `messages_url` instead of `messages`, the CRUD export tool returns `file.path`/`download_url` with no base64 `contents`, the assistant routes can answer 429. ERP: `import_file` returns `{"queued": true}`, `submitEInvoice` returns a `Queued` row with no `external_id`. `sanctum.stateful` is no longer an allow-list for the session stack.

Divergences from the plan:
- Task 1 Step 5 and Task 43 were not run: both need writes to the PostgreSQL developer database (a posted invoice, 900k seeded rows). Task 1 is covered by the query-log assertion; the three Task 43 plans (CRM counterparty search, ERP `PartyResource` sort, anonymous product list) stay open for a throwaway database.
- Task 3: tests run MES on the `database` queue connection (`phpunit.xml`), since the shipped `redis` default needs a live Redis.
- Task 6: `ProcessMachineMessageJob` keeps a finite `retryUntil` (`mes.machine.retry_until_minutes`, 1440) instead of none, because releases with `tries = 0` were unbounded.
- Task 10: the freshness check runs on the first attempt only.
- Task 14: the index existence memo forgets one shared key on create, delete and alias swap; the per-job flush stays process-local.
- Task 15: a content create always reindexes; a change to both an extender and its content indexes twice.
- Task 17: the inert `modules.cache` keys were dropped; a cached command class that no longer exists triggers a rescan. The final review added a directory-mtime fingerprint so a new command shows without a flush.
- Task 27: the tags table sorts through a join with `COALESCE`, and `HasTable` qualifies its date filters for it.
- Task 31: a bank statement imports in one transaction (chunked inserts inside) and is re-checked under lock; deleting the stored file after import is deferred.
- Task 37: a minute whose last value is missing is skipped and logged.
- Task 38: the verifier counts distinct locales, workers take a try-lock, the stale cursor is cleared on phase exit, and the retired delete is bounded by an id ceiling captured at start.
- Task 39: only a positive vector-availability answer is cached.
- Task 40: a failed import run is recorded in nullable `failed_at`/`failure` columns, not a new status case.
- Task 41: closure proposals dedupe by outcome; the query bound is measured with unsatisfied policies; `threshold` evidence is left out of the outcome comparison.
- Task 42: the tag reindex has its own `ReindexTaggedContentsRangeJob`; geocoding is bounded by `retryUntil` and a real backoff.
- After delivery (2026-12-10): the index and column migrations this plan created (`add_notifications_read_index`, `add_version_history_indexes`, `add_model_embeddings_model_key_index`, `add_media_content_hash_column`, `add_contents_list_indexes`, `add_crm_name_indexes`, `add_erp_reporting_indexes`, `add_mes_time_window_indexes`, `add_sao_sweep_indexes`, `add_issues_synced_until_to_sao_project_bindings`, `add_failure_to_sao_import_runs`) were folded into the create migrations of their tables, per the pre-stable rule; the media `content_hash` backfill went with them. The VAT protocol and MES lot sequence tables keep their own create migrations.
- Final review: `SubmitEInvoiceJob` uniqueness expires after `erp.einvoice.requeue_queued_after_minutes`, so `erp:einvoice:refresh-statuses` can re-dispatch a lost job; the VAT protocol counter is taken after the journal post; the MES lot sequence re-reads a lost creation race with a locking read. New lock queries inside existing `ConnectionScopedModels` transactions use that helper.

## Global Constraints

- No new Composer or npm dependency.
- Every PHP file `declare(strict_types=1)`, explicit parameter and return types, `final`/`readonly` where the siblings use them, `#[Override]` on overrides.
- Type coverage stays at 100% (`composer test:type-coverage`); never widen to `mixed`.
- Tests live in the owning module's `tests/`; no class, trait, interface or enum declared inside a test file (stubs go in `Modules/<Name>/tests/Stubs/`).
- The suite runs on SQLite (`phpunit.xml`); a PostgreSQL-only assertion is `->skip()` unless `DB::getDriverName() === 'pgsql'`. Queries portable across MySQL, PostgreSQL, Oracle and SQLite.
- Pint from the application root with an explicit file list: `vendor/bin/pint --format agent <files>`. Never with `--dirty` for module files, never with an empty list.
- Business output unchanged: numbers, ordering, statuses, emitted records. The acceptance gates and the `measured_call` helper are the ones in `docs/superpowers/plans/2026-07-13-global-performance-optimization.md` ("Execution Rules", "Acceptance Gates", "Measurement Pattern"); reuse them, do not restate them.
- Each module is a git submodule: commit in the module repository first (`git -C Modules/<Name> ...`), then the application repository records the submodule bump at the end of each phase. No `Co-Authored-By` line in commit messages.
- An added, removed or renamed env var or config key is documented in the owning module `README.md`, and in `.env.example` when it is an env var (`tests/Unit/EnvExampleCoversConfigTest.php` enforces the second).
- A behavior worth documenting updates the module `docs/` and `docs/rag/` in the same task.
- `core.model_connections` and `erp.model_connections` stay frozen; queries and transactions derive from the owning model (`ConnectionScopedModels`, `ConnectionScopedTransaction` in ERP).

## Review Focus

Inputs the spec implies but no audit measured; each line's test is pinned to the task named.

1. A posting of an invoice on PostgreSQL with taxed lines: it must succeed and allocate consecutive protocol numbers. Task 1.
2. A stateful request (Referer on a `sanctum.stateful` host) must keep its session id and leave one stored session. Task 2.
3. A job on any queue a module dispatches to must have a Horizon supervisor on the same connection, in every configured environment. Task 3.
4. A CRUD list with `pagination=100000` or `from=1` and no `to` must be refused or capped, never streamed whole. Task 22.
5. Two concurrent posts, conversions or completions of the same record must produce one journal, one opportunity, one lot code. Tasks 8, 34, 35.

## Task dependencies

- Phase 0 (Tasks 1-8) has no dependency; run it first and ship it alone if needed.
- Task 3 before every task that adds a queue or a supervisor: 11, 12, 30, 31, 32.
- Task 4 before Task 10 and Task 38 (retry windows assume `retry_after` above job timeouts).
- Task 1 before Task 34 (the lot code reuses its locked-counter pattern).
- Task 11 before Task 42 (the tag reindex fan-out reuses `ReindexSearchRangeJob`).
- Task 14 before Task 15 (the extender fix relies on the memoized index check).
- Task 20 before Task 21 (ERP forms reuse the `*Options` support pattern Task 20 introduces).
- Task 27 before Task 26 (the tag graph cache assumes the CMS tag indexes); Task 28 before Task 24 (the OEE subquery assumes the MES operation indexes).
- Task 29 before Task 38 and Task 39 (switch progress and vector availability assume the `model_key` index).
- Task 30 before Task 35 (SAO ingest claims the delivery before the rate-limit change).
- Task 6 before Task 32 (reprocessing dispatches the unique job).
- Task 43 after Phase 4; Task 44 last.
- Tasks inside one phase that touch different modules may run in parallel; two tasks never edit the same file (Tasks 1, 8 and 34 all touch `InvoicePostingService.php` and run in that order).

---

## Phase 0: bugs that stop a flow (P0)

### Task 1: VAT protocol number from a locked counter row

**Files:**
- Create: `Modules/ERP/database/migrations/2026_12_10_000100_create_erp_vat_protocol_sequences_table.php`
- Create: `Modules/ERP/app/Models/VatProtocolSequence.php`
- Modify: `Modules/ERP/app/Services/Accounting/VatRegisterService.php:101-110`
- Test: `Modules/ERP/tests/Feature/Accounting/VatRegisterProtocolNumberTest.php`

**Interfaces:**
- Produces: `VatProtocolSequence` (`company_id`, `register_type`, `fiscal_year_id`, `last_number`; unique on the first three) and `VatRegisterService::nextProtocolNumber(ConnectionScopedModels $models, int $company_id, string $register_type, int $fiscal_year_id): int` keeping its signature, implemented as `DocumentNumberAllocator::allocate()` does (`Modules/ERP/app/Services/Accounting/DocumentNumberAllocator.php:51-99`): lock the row with `lockForUpdate()->first()`, create it when missing and re-lock, increment, return.

- [x] **Step 1: Write the failing test**

```php
it('allocates consecutive protocol numbers without a locking aggregate', function (): void {
    DB::enableQueryLog();
    $first = postTaxedInvoice();   // helper in the test file: factory invoice with one line carrying a tax_code_id, posted_at set and saved
    $second = postTaxedInvoice();
    expect(VatRegisterEntry::query()->pluck('protocol_number')->sort()->values()->all())->toBe([1, 2]);
    expect(collect(DB::getQueryLog())->pluck('query'))->each->not->toMatch('/max\(.*protocol_number/i');
});
it('seeds the counter from existing entries', function (): void { /* insert a VatRegisterEntry with protocol 7, run the migration seed step, expect last_number 7 and the next allocation 8 */ });
```

- [x] **Step 2: Run the test, expect FAIL** (`max(protocol_number)` query present)

Run: `php artisan test --compact Modules/ERP/tests/Feature/Accounting/VatRegisterProtocolNumberTest.php`

- [x] **Step 3: Write the migration** (table, unique index, seed `last_number` from `MAX(protocol_number)` grouped by the triple), the model (`$fillable`, `casts()`), and rewrite `nextProtocolNumber()`.

- [x] **Step 4: Run the test and the ERP accounting suite, expect PASS**

Run: `php artisan test --compact Modules/ERP/tests/Feature/Accounting`

- [-] **Step 5: On a PostgreSQL development database, post one taxed invoice from the backoffice and confirm no `0A000`** — not run: the developer database is not migrated or written by the agent; covered by the query-log assertion (no aggregate lock) and the savepoint race test; needs a PostgreSQL run before release.

- [x] **Step 6: Pint and commit in `Modules/ERP`**

```bash
vendor/bin/pint --format agent Modules/ERP/app/Services/Accounting/VatRegisterService.php Modules/ERP/app/Models/VatProtocolSequence.php Modules/ERP/database/migrations/2026_12_10_000100_create_erp_vat_protocol_sequences_table.php Modules/ERP/tests/Feature/Accounting/VatRegisterProtocolNumberTest.php
git -C Modules/ERP add -A && git -C Modules/ERP commit -m "fix(accounting): allocate VAT protocol numbers from a locked counter row"
```

### Task 2: Sanctum stateful middleware runs once

**Files:**
- Modify: `bootstrap/app.php:57-62` (remove `EnsureFrontendRequestsAreStateful::class` from the `web` append), `bootstrap/app.php:76-85` (remove it from the `auth` group)
- Test: `tests/Feature/Http/StatefulRequestKeepsSessionTest.php`

- [x] **Step 1: Write the failing test**

```php
it('keeps the session id and one stored session on a stateful request', function (): void {
    $dir = sys_get_temp_dir() . '/laraplate-sessions-' . Str::random(8);
    File::ensureDirectoryExists($dir);
    config()->set(['session.driver' => 'file', 'session.files' => $dir]);
    Route::middleware('web')->get('/_probe', fn () => session()->getId());
    $referer = 'https://' . explode(',', config('sanctum.stateful')[0] ?? 'localhost')[0] . '/app';
    $first = $this->withHeader('Referer', $referer)->get('/_probe');
    $cookie = $first->getCookie(config('session.cookie'), decrypt: false)->getValue();
    $second = $this->withHeader('Referer', $referer)->withUnencryptedCookie(config('session.cookie'), $cookie)->get('/_probe');
    expect($second->getContent())->toBe($first->getContent());
    expect(count(File::files($dir)))->toBe(1);
});
```

- [x] **Step 2: Run the test, expect FAIL** (second id differs)

- [x] **Step 3: Remove the middleware from both groups.** Then run `php artisan test --compact tests/Feature Modules/Core/tests/Feature/Auth Modules/Core/tests/Feature/Http`: if a test authenticates an `api/*` route by session cookie, add `$middleware->statefulApi();` in `bootstrap/app.php` instead of restoring the removed lines.

- [x] **Step 4: Run the test, expect PASS**

- [x] **Step 5: Pint and commit in the application repository**

```bash
vendor/bin/pint --format agent bootstrap/app.php tests/Feature/Http/StatefulRequestKeepsSessionTest.php
git add bootstrap/app.php tests/Feature/Http/StatefulRequestKeepsSessionTest.php && git commit -m "fix(http): run Sanctum's stateful middleware once per request"
```

### Task 3: a Horizon supervisor for every queue a job uses

**Files:**
- Modify: `config/horizon.php:183-270`
- Modify: `Modules/MES/config/config.php:18` (`MES_QUEUE_CONNECTION` default `redis`), `Modules/MES/README.md:77,104`, `.env.example:312`
- Test: `tests/Unit/HorizonSupervisesEveryQueueTest.php`

**Interfaces:**
- Produces supervisors in `horizon.defaults`: `supervisor-default` (`default`, `outbox`), `supervisor-ai-long` (`translations`, `media_analysis`, timeout 330), `supervisor-geocoding` (`geocoding`, 1 process), `supervisor-mes` (`mes`, `mes-machine`), `supervisor-imports` (`imports`, used by Task 12). Environments `production`, `staging`, `local`, each naming every default supervisor.

- [x] **Step 1: Write the failing test**

```php
it('supervises every queue a job is dispatched to', function (): void {
    $sources = collect(File::allFiles(base_path('app')))->merge(collect(glob(base_path('Modules/*/app'), GLOB_ONLYDIR))->flatMap(fn (string $d) => File::allFiles($d)))->filter(fn ($f) => $f->getExtension() === 'php');
    $literal = $sources->flatMap(fn ($f) => Str::matchAll("/onQueue\\(['\"]([a-z_-]+)['\"]\\)/", $f->getContents()));
    $configured = collect([config('scout.queue.queue'), config('mes.queue.name'), config('mes.machine.queue'), 'default']);
    $supervised = collect(config('horizon.defaults'))->flatMap(fn (array $s) => (array) $s['queue']);
    expect($literal->merge($configured)->unique()->diff($supervised)->values()->all())->toBe([]);
    expect(collect(config('horizon.defaults'))->pluck('connection')->unique()->all())->toBe(['redis']);
    expect(config('mes.queue.connection'))->toBe('redis');
    foreach (['production', 'staging', 'local'] as $env) {
        expect(array_keys(config("horizon.environments.$env")))->toEqualCanonicalizing(array_keys(config('horizon.defaults')));
    }
});
```

- [x] **Step 2: Run the test, expect FAIL** listing `default`, `outbox`, `translations`, `media_analysis`, `geocoding`, `mes`, `mes-machine`

- [x] **Step 3: Add the supervisors and the `staging` environment; change the MES default connection; update MES README (`MES_QUEUE_CONNECTION` now defaults to `redis`, the `database` value needs a `queue:work database` process outside Horizon) and `.env.example`.**

- [x] **Step 4: Run the test and `tests/Unit/EnvExampleCoversConfigTest.php`, expect PASS**

- [x] **Step 5: Pint and commit** (MES in `Modules/MES`, the rest in the application)

### Task 4: `retry_after` above the longest job timeout

**Files:**
- Modify: `config/queue.php:70` (default `1000`), `.env.example:75` (`REDIS_QUEUE_RETRY_AFTER=1000`)
- Test: `tests/Unit/QueueRetryAfterExceedsJobTimeoutsTest.php`

- [x] **Step 1: Write the failing test**: reflect every class under `Modules/*/app/Jobs` and `app/Jobs` implementing `ShouldQueue`, read its `timeout` property default (null means `config('scout.queue.timeout')` for `CommonSearchJob` subclasses, else 60), take the max with every `horizon.defaults.*.timeout` and `horizon.environments.*.*.timeout`, and assert `config('queue.connections.redis.retry_after') > $max`.

- [x] **Step 2: Run, expect FAIL** (90 or 180 against 960)

- [x] **Step 3: Set the defaults.** Mention the rule in `README.md` next to the queue section if one exists; otherwise in `Modules/Core/README.md` under queues.

- [x] **Step 4: Run, expect PASS. Commit in the application repository.**

### Task 5: one `MqttMessageRouter` for the bridge and the ingest

**Files:**
- Modify: `Modules/MES/app/Providers/MESServiceProvider.php:116-117` (add `$this->app->singleton(MqttMessageRouter::class);`)
- Test: `Modules/MES/tests/Feature/Machine/Mqtt/MqttRouterReloadReachesIngestTest.php`

- [x] **Step 1: Write the failing test**

```php
it('routes a source created after startup once the bridge reloads', function (): void {
    $first = MachineSource::factory()->mqtt()->create(['mqtt_topic' => 'plant/a/#']); // use the factory state the module has for MQTT sources
    $ingest = app(MqttIngest::class);
    expect(app(MqttMessageRouter::class)->sourceFor('plant/a/m1')?->id)->toBe($first->id);
    $second = MachineSource::factory()->mqtt()->create(['mqtt_topic' => 'plant/b/#']);
    app(MqttMessageRouter::class)->subscriptions();                       // what MachineBridge::tick() calls on reload
    $router = (new ReflectionProperty($ingest, 'router'))->getValue($ingest);
    expect($router->sourceFor('plant/b/m1')?->id)->toBe($second->id);
});
```

- [x] **Step 2: Run, expect FAIL** (`null`)
- [x] **Step 3: Register the singleton.**
- [x] **Step 4: Run the test and `Modules/MES/tests/Feature/Machine`, expect PASS. Pint, commit in `Modules/MES`.**

### Task 6: `ProcessMachineMessageJob` unique, idempotent, not expiring

**Files:**
- Modify: `Modules/MES/app/Jobs/ProcessMachineMessageJob.php` (implement `ShouldBeUnique`; `uniqueId(): string` returns `(string) $this->machine_message_id`; `public int $uniqueFor = 300`; delete `retryUntil()`; in `handle()` return before `attempts` update when `$message->status === MachineMessageStatus::Processed->value && ! $this->reprocess`)
- Modify: `Modules/MES/app/Machine/MachineWatchdog.php:174-179` (`->select(['id', 'source_id'])` before `each`)
- Test: `Modules/MES/tests/Feature/Jobs/ProcessMachineMessageJobDedupTest.php`

- [x] **Step 1: Write the failing tests**: (a) `Queue::fake()`, dispatch twice for one pending message, `Queue::assertPushed(ProcessMachineMessageJob::class, 1)`; (b) a `Processed` message handled again calls `MachineMessageProcessor::process` zero times (Mockery spy); (c) `retryUntil` method no longer exists (`method_exists` false); (d) the watchdog sweep's query selects only `id, source_id` (query log).
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.** Keep `$tries = 0` and `$maxExceptions = 3` (`ProcessMachineMessageJob.php:41-43`).
- [x] **Step 4: Run the test and `Modules/MES/tests/Feature/Jobs`, expect PASS. Pint, commit in `Modules/MES`.**

### Task 7: `TranslateModelJob` survives throttling

**Files:**
- Modify: `Modules/AI/app/Jobs/TranslateModelJob.php:32` (remove `$tries`; add `public int $maxExceptions = 3;` and `retryUntil(): DateTimeInterface` returning `now()->addMinutes((int) config('ai.features.translations.retry_until_minutes', 1440))`)
- Modify: `Modules/AI/config/config.php` (new key next to `features.embeddings.retry_until_minutes:55`), `Modules/AI/README.md`
- Test: `Modules/AI/tests/Feature/Jobs/TranslateModelJobRetryTest.php`

- [x] **Step 1: Write the failing test**: `retryUntil()` is at least 1439 minutes ahead; `(new ReflectionClass(TranslateModelJob::class))->hasProperty('tries')` is false; `maxExceptions` is 3; with `RateLimiter::for('translations', fn () => Limit::perMinute(0))`, calling the `RateLimited` instance from `middleware()` directly with a Mockery spy for `$next` and a `Mockery::mock(Job::class)` expecting `release()` once leaves the model untranslated and the spy uncalled.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement, document the key in the AI README (same style as the embeddings entry).**
- [x] **Step 4: Run, expect PASS. Pint, commit in `Modules/AI`.**

### Task 8: posting markers written inside the posting transaction

**Files:**
- Modify: `Modules/ERP/app/Services/Accounting/InvoicePostingService.php:120` (after the in-memory assignment, `$models->query(Invoice::class)->whereKey($locked->id)->update(['journal_entry_id' => $this->modelId($entry)]);` inside the transaction)
- Modify: `Modules/ERP/app/Services/Inventory/DeliveryNoteInventoryService.php:114` (same for `inventory_posted_at`)
- Test: `Modules/ERP/tests/Feature/Accounting/InvoicePostingIdempotencyTest.php`

- [x] **Step 1: Write the failing test**

```php
it('posts once even when the caller never saves the marker', function (): void {
    $invoice = postableInvoice();            // helper: factory invoice with lines, not posted
    $invoice->posted_at = now();
    app(InvoicePostingService::class)->post($invoice);
    app(InvoicePostingService::class)->post(Invoice::query()->findOrFail($invoice->id)->fill(['posted_at' => now()]));
    expect(JournalEntry::query()->count())->toBe(1);
    expect(Invoice::query()->findOrFail($invoice->id)->journal_entry_id)->not->toBeNull();
});
```
Same shape for the delivery note (`StockMovement` count 1).

- [x] **Step 2: Run, expect FAIL** (2 journal entries)
- [x] **Step 3: Implement both updates.**
- [x] **Step 4: Run the test and `Modules/ERP/tests/Feature/Accounting Modules/ERP/tests/Feature/Inventory`, expect PASS. Pint, commit in `Modules/ERP`.**

## Phase 1: queue platform and limiters (T1, T2)

### Task 9: indexing limiter keyed per worker and configurable

**Files:**
- Modify: `Modules/Core/app/Providers/RouteServiceProvider.php:43-50`
- Modify: `Modules/Core/config/config.php:25-28` (add `indexing_per_worker` from `INDEXING_QUEUE_RATE_PER_MINUTE` default 300, `indexing_global` from `INDEXING_QUEUE_GLOBAL_RATE_PER_MINUTE` default 1200), `Modules/Core/README.md`, `.env.example`
- Test: `Modules/Core/tests/Feature/Search/IndexingRateLimiterTest.php`

- [x] **Step 1: Write the failing test**: with `app()->detectEnvironment(fn () => 'production')`, `RateLimiter::limiter('indexing')()` returns two `Limit`s; the first key starts with `indexing.worker.` and contains `(string) getmypid()`; the maxAttempts are the configured values.
- [x] **Step 2: Run, expect FAIL** (key `indexing.worker`)
- [x] **Step 3: Implement**: `->by('indexing.worker.' . gethostname() . '.' . getmypid())`.
- [x] **Step 4: Run the test and `EnvExampleCoversConfigTest`, expect PASS. Pint, commit in `Modules/Core`; `.env.example` in the application.**

### Task 10: embeddings backfill drains instead of expiring

**Files:**
- Modify: `Modules/AI/app/Jobs/GenerateEmbeddingsJob.php:94-112`
- Test: `Modules/AI/tests/Feature/Jobs/GenerateEmbeddingsJobPacingTest.php`

**Interfaces:**
- `middleware()` returns `[]` when the job is a no-op: add `private function isNoOp(): bool` that loads the model and compares the stored `content_hash` for the target key and locale with the current one, reusing the hash computation `handle()` already does (extract it into `private function contentHash(Model $model, string $locale): string` if it is inline).
- `retryUntil()` returns `now()->addMinutes(max($configured, (int) ceil(Queue::size(self::QUEUE) / max(1, $perMinute)) + 60))` where `$perMinute = (int) config('core.queue_rate_limits.embeddings', 10)`.

- [x] **Step 1: Write the failing tests**: (a) a model whose embedding for the target key already matches returns `[]` from `middleware()`; (b) with `Queue::size` faked to 30,000 and 10/min, `retryUntil()` is at least 3,060 minutes ahead.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run the test and `Modules/AI/tests/Feature/Jobs`, expect PASS. Pint, commit in `Modules/AI`.**

### Task 11: reindex fans out in key ranges

**Files:**
- Create: `Modules/Core/app/Search/Jobs/ReindexSearchRangeJob.php`
- Modify: `Modules/Core/app/Search/Jobs/ReindexSearchJob.php:102`
- Test: `Modules/Core/tests/Feature/Search/ReindexSearchFanOutTest.php`

**Interfaces:**
- `ReindexSearchRangeJob::__construct(string $modelClass, int|string $fromKey, int|string $toKey)` extends `CommonSearchJob`, `handle()` runs `$modelClass::makeAllSearchableQuery()->whereBetween($keyName, [$fromKey, $toKey])->get()` through `queueMakeSearchable()`.
- `ReindexSearchJob::reindex()` dispatches a `Bus::batch()` of range jobs sized by `config('scout.chunk.searchable', 500)`, named `reindex:{modelClass}`, instead of walking the table.

- [x] **Step 1: Write the failing test**: 1,250 searchable fixture rows (`Modules/Core/tests/Stubs` searchable model) -> `Bus::fake()`; running `ReindexSearchJob` pushes one batch with 3 range jobs whose ranges cover every key once; running one range job indexes only its rows (query log: one select with `between`).
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.** Keep the `DeferredSearchIndexing` path (`Searchable.php:95`) untouched.
- [x] **Step 4: Run the test and `Modules/Core/tests/Feature/Search`, expect PASS. Pint, commit in `Modules/Core`.**

### Task 12: import job resumable and supervised

**Files:**
- Modify: `Modules/Core/app/Jobs/ProcessImportSessionJob.php:31` (`$timeout` from `config('core.import.job_timeout_seconds', 3600)`, `onQueue('imports')`, `$tries = 3`, `$maxExceptions = 3`)
- Modify: `Modules/Core/app/Import/Support/ImportRunner.php:48` (resume from `ImportSession->processed_rows` instead of zeroing counters; skip the first N source rows)
- Modify: `Modules/Core/config/config.php` (new `import.job_timeout_seconds`), `Modules/Core/README.md`
- Test: `Modules/Core/tests/Feature/Import/ImportRunnerResumeTest.php`

- [x] **Step 1: Write the failing test**: a session with `processed_rows = 3` and a 5-row source processes rows 4 and 5 only and ends with `processed_rows = 5`; the job's queue is `imports` and `timeout` 3600.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.** JSON streaming (`JsonSourceReader.php:68`) stays as is: mark `- [-]` here with "deferred, see spec Deferred".
- [x] **Step 4: Run the test and `Modules/Core/tests/Feature/Import`, expect PASS. Pint, commit in `Modules/Core`.**

### Task 13: maintenance schedule and shared failover cache

**Files:**
- Create: `Modules/Core/app/Console/PruneNotificationsCommand.php` (`notifications:prune`, deletes `read_at < now - config('core.notifications.retention_days', 90)` in chunks of 1,000 by id)
- Modify: `Modules/Core/app/Providers/CoreServiceProvider.php:418-425` (schedule `queue:prune-failed --hours=168` daily, `queue:prune-batches --hours=48` daily, `sanctum:prune-expired --hours=24` daily, `horizon:snapshot` every five minutes, `notifications:prune` daily, all `onOneServer()`)
- Modify: `config/cache.php:97-103` (`failover` -> `['redis', 'database']`), `Modules/Core/config/config.php` (`notifications.retention_days`), `Modules/Core/README.md`
- Test: `Modules/Core/tests/Feature/Console/MaintenanceScheduleTest.php`, `Modules/Core/tests/Feature/Console/PruneNotificationsCommandTest.php`

- [x] **Step 1: Write the failing tests**: the resolved `Schedule` contains each command with `onOneServer`; the prune command deletes a 100-day-old read notification and keeps an unread one and a 10-day-old read one; `config('cache.stores.failover.stores')` is `['redis', 'database']`.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run, expect PASS. Pint, commit (`Modules/Core`, then the application for `config/cache.php`).**

## Phase 2: shared request cost (T3, T4, T5)

### Task 14: index existence checked once per process

**Files:**
- Create: `Modules/Core/app/Search/Support/IndexExistenceMemo.php`
- Modify: `Modules/Core/app/Search/Traits/Searchable.php:99-101`
- Test: `Modules/Core/tests/Feature/Search/IndexExistenceMemoTest.php`

**Interfaces:**
- `final class IndexExistenceMemo { public static function known(string $index): bool; public static function remember(string $index): void; public static function flush(): void; }` backed by a static array and a cache entry `CacheManager::key('search', 'index_exists', $index)` with TTL `config('scout.index_exists_ttl_seconds', 3600)`. `flush()` runs on `Queue::before` through the existing job listener and when an engine `createIndex`/`deleteIndex` runs.
- `queueMakeSearchable()` skips `ensureIndexesForModels()` for models whose `searchableAs()` is `known()`.

- [x] **Step 1: Write the failing test**: save two instances of a searchable stub; a Mockery spy on the resolved engine's `checkIndex` is called once; after `IndexExistenceMemo::flush()` a third save calls it again.
- [x] **Step 2: Run, expect FAIL** (called twice)
- [x] **Step 3: Implement.**
- [x] **Step 4: Run the test and `Modules/Core/tests/Feature/Search`, expect PASS. Pint, commit in `Modules/Core`.**

### Task 15: extender and sync saves index a content once

**Files:**
- Modify: `Modules/CMS/app/Models/Concerns/ExtendsContentTrait.php:44-49` (wrap in `DB::afterCommit`; skip when the content was saved in the same extender save, tracked by a `private bool $contentIndexedInThisSave` set where `contentDirtyViaMerge` triggers the content save)
- Modify: `Modules/SAO/app/Services/IssueSyncService.php:160` (`if ($ticket->isDirty()) { $ticket->save(); }`)
- Test: `Modules/Shop/tests/Feature/Products/ProductSaveIndexesOnceTest.php`, `Modules/SAO/tests/Feature/Services/IssueSyncUnchangedTicketTest.php`

- [x] **Step 1: Write the failing tests**: `Event::fake([ModelRequiresIndexing::class])`; saving a product with a changed content title dispatches the event once for that content; syncing an issue whose title and status match the ticket dispatches nothing and leaves `updated_at` unchanged.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run both module suites' touched folders, expect PASS. Pint, commit in `Modules/CMS`, `Modules/SAO` (tests in `Modules/Shop`, `Modules/SAO`).**

### Task 16: settings overlay as one flat cache entry

**Files:**
- Modify: `Modules/Core/app/Services/PerModelSettingResolver.php:72-80` (add `public function overlay(): array` returning `config key => value` for every setting that maps to a config key, cached under `CacheManager::key('settings', 'overlay')` with `self::cacheLabels()` and `self::cacheTtl()`)
- Modify: `Modules/Core/app/Http/Middleware/ApplyDatabaseSettingsOverlay.php:37` and `Modules/Core/app/Listeners/ApplySettingsOverlayBeforeJob.php` (apply `overlay()` with one `config()->set()`)
- Modify: the overlay class the middleware calls (`applyFromDatabase`) to accept the flat array; `collection()` and `group()` stay for the admin pages
- Test: `Modules/Core/tests/Feature/Settings/SettingsOverlayCacheTest.php`

- [x] **Step 1: Write the failing test**: with 50 settings in 5 groups and a warm cache, a request to a `web` probe route runs 0 `core_settings` queries and the overlay cache key is read once (`Cache::spy()` or the array store's hit counter through `measured_call`); a setting saved invalidates the overlay (label flush) and the next request sees the new value in `config()`.
- [x] **Step 2: Run, expect FAIL** (6 cache reads, models hydrated)
- [x] **Step 3: Implement.** Record before/after in the evidence table (cache reads, queries, peak memory).
- [x] **Step 4: Run the test and `Modules/Core/tests/Feature/Settings`, expect PASS. Pint, commit in `Modules/Core`.**

### Task 17: boot without database and filesystem scans

**Files:**
- Modify: `config/modules.php:277-296` (add `'cache' => ['enabled' => true, 'driver' => null, 'key' => 'laravel-modules', 'lifetime' => 60]`)
- Modify: `Modules/Core/app/Helpers/helpers.php:288` (`translations()` memoized in a static for the process)
- Modify: `Modules/Core/app/Providers/CoreServiceProvider.php:415-450` (schedule registration only `if ($this->app->runningInConsole())`), `Modules/Core/app/Overrides/ModuleServiceProvider.php:24,155` (command class list cached under `CacheManager::key('modules', 'commands', $module)` for an hour, console only)
- Test: `Modules/Core/tests/Feature/BootCostTest.php`

- [x] **Step 1: Write the failing test**: with the module cache warm, a `web` probe request runs 0 queries against `core_modules` and 0 against the cron table; `translations()` called twice returns the same array, and after creating a new `lang/xx` directory between the calls the second call still returns the first array (the memo holds for the process).
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.** Document `modules.cache` in `Modules/Core/README.md` (modules section) since `Module` save already flushes it.
- [x] **Step 4: Run the test and `Modules/Core/tests/Feature/Helpers`, expect PASS. Pint, commit (`Modules/Core`, then the application for `config/modules.php`).**

### Task 18: per-row permission check without `once()`

**Files:**
- Modify: `Modules/Core/app/Authorization/PermissionExistenceMemo.php:33-39` (`private static array $known = []` keyed `"$permissionClass|$permission"`; `public static function flush(): void`)
- Modify: `Modules/Core/app/Models/Concerns/HasValidations.php:190-230` (memoize the select decision per `(auth id, class)` in a static map flushed with the memo)
- Modify: the Core permission observer or `Permission` model events to call `PermissionExistenceMemo::flush()` on saved/deleted; `Queue::before` flushes both maps
- Test: `Modules/Core/tests/Feature/Authorization/RetrievedPermissionMemoTest.php`

- [x] **Step 1: Write the failing test**: hydrating 100 rows of a guarded stub as a non-superadmin runs 1 permission `exists` query and 1 user permission check (query log on `permissions` and the user permission tables); creating a new permission then hydrating again runs them once more.
- [x] **Step 2: Run, expect FAIL** (100 or more)
- [x] **Step 3: Implement.**
- [x] **Step 4: Run the test and `Modules/Core/tests/Feature/Authorization`, expect PASS. Pint, commit in `Modules/Core`.**

### Task 19: notification poll and CORS preflight cache

**Files:**
- Modify: `app/Providers/Filament/AdminPanelProvider.php:141-142` (`->databaseNotificationsPolling('60s')`)
- Create: `Modules/Core/database/migrations/2026_12_10_000200_add_notifications_read_index.php` (index `(notifiable_type, notifiable_id, read_at, created_at)` named `notifications_unread_idx`)
- Modify: `config/cors.php:31` (`'max_age' => 7200`)
- Test: `Modules/Core/tests/Feature/Database/NotificationsIndexTest.php`, `tests/Feature/CorsConfigTest.php`

- [x] **Step 1: Write the failing tests**: `Schema::hasIndex('notifications', 'notifications_unread_idx')`; `config('cors.max_age')` is 7200; the admin panel's polling interval is `60s`.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run, expect PASS. Pint, commit (`Modules/Core`, then the application).**

## Phase 3: bounded reads (T6, T7)

### Task 20: bounded selects in CRM, CMS, SAO and Shop forms

**Files:**
- Create: `Modules/CRM/app/Filament/Support/CounterpartyOptions.php`
- Modify: `Modules/CRM/app/Filament/Resources/Contacts/Schemas/ContactForm.php:33-37`, `Modules/CRM/app/Filament/Resources/Leads/Tables/LeadsTable.php:72`
- Modify: `Modules/CMS/app/Filament/Resources/Comments/Schemas/CommentForm.php:23-27` (`->searchable()` on both; or `Placeholder` showing the label since they are disabled), `Modules/CMS/app/Filament/Resources/Contributors/Schemas/ContributorForm.php:21` (`->searchable()`)
- Modify: `Modules/SAO/app/Filament/Resources/Tickets/Schemas/TicketForm.php:48,50` (`->searchable()`)
- Modify: `Modules/Shop/app/Filament/Resources/Products/Schemas/ProductForm.php:91` (`getSearchResultsUsing` + `getOptionLabelUsing`, limit 50), `:198,567` (labels from one memoized `whereIn` map per request: `ProductForm::itemLabels(array $ids): array`)
- Test: `Modules/CRM/tests/Feature/Filament/CounterpartyOptionsTest.php`, `Modules/CMS/tests/Feature/Filament/CommentFormBoundedSelectsTest.php`, `Modules/SAO/tests/Feature/Filament/TicketFormBoundedSelectsTest.php`, `Modules/Shop/tests/Feature/Filament/ProductFormOptionsTest.php`

**Interfaces:**
- `final class CounterpartyOptions { public static function search(string $search): array /* id => name, max 50, ordered by name */; public static function labels(array $ids): array; public static function label(int|string $id): ?string; }` modeled on `Modules/ERP/app/Filament/Support/PartySelect.php`. The contact select uses `->getSearchResultsUsing([CounterpartyOptions::class, 'search'])->getOptionLabelsUsing([CounterpartyOptions::class, 'labels'])` with no `->options()` and no `->preload()`; the lead conversion select uses `search` and `label` and drops `limit(200)`.

- [x] **Step 1: Write the failing tests**: with 60 counterparties, `search('')` returns 50 and `search('zz')` returns the matching ones only, `label` resolves one; `ProductForm::itemLabels([...3 ids])` runs 1 query; the `Select` components named `content_id`, `user_id` (comment form), `user_id` (contributor form), `reporter_id`, `assignee_id` (ticket form) report `isSearchable()` true when read from the schema built by `CommentForm::configure(Schema::make())`, `ContributorForm::configure(...)`, `TicketForm::configure(...)` and walked with `getComponents(withHidden: true)` through the nested containers.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run each module's `tests/Feature/Filament`, expect PASS. Pint, commit in each module.**

### Task 21: bounded selects in ERP document forms

**Files:**
- Create: `Modules/ERP/app/Filament/Support/ItemOptions.php`, `Modules/ERP/app/Filament/Support/WarehouseOptions.php`, `Modules/ERP/app/Filament/Support/OrderLineOptions.php` (`search(string $search, ?int $orderId)` scoped to the selected order and the current company)
- Modify: `Modules/ERP/app/Filament/Resources/DeliveryNotes/Schemas/DeliveryNoteForm.php:57-80`, `Modules/ERP/app/Filament/Resources/GoodsReceipts/Schemas/GoodsReceiptForm.php:48-72`
- Test: `Modules/ERP/tests/Feature/Filament/DocumentFormOptionsTest.php`

- [x] **Step 1: Write the failing test**: with 60 items and 60 order lines across two orders, `ItemOptions::search('')` returns 50; `OrderLineOptions::search('', $orderA->id)` returns only order A's lines; `label` resolves one.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement**, following `CounterpartyOptions` from Task 20.
- [x] **Step 4: Run `Modules/ERP/tests/Feature/Filament`, expect PASS. Pint, commit in `Modules/ERP`.**

### Task 22: CRUD read caps

**Files:**
- Modify: `Modules/Core/app/Http/Requests/ListRequest.php:33-38` (`pagination`, `limit`: `max:` from `config('core.crud.max_page_size', 500)`; `to`: `required_with:from`, `gte:from`, and a closure rule refusing `to - from + 1 > max_page_size`)
- Modify: `Modules/Core/app/Services/Crud/CrudService.php:809` (history `take($requestData->limit ?? config('core.crud.max_history', 200))`), `:909` (tree without key: `->limit(config('core.crud.max_page_size'))`), `:1509` (computed facet: `count()` first; above `config('core.crud.max_facet_rows', 5000)` throw `ValidationException` "facet too large")
- Modify: `Modules/Core/config/config.php` (`crud.max_page_size`, `crud.max_history`, `crud.max_facet_rows`), `Modules/Core/README.md`, `Modules/Core/docs/` API page describing list parameters, `docs/rag/` developer entry for the CRUD API
- Test: `Modules/Core/tests/Feature/Crud/ListRequestBoundsTest.php`

- [x] **Step 1: Write the failing tests**: `pagination=100000` -> 422; `from=1` without `to` -> 422; `from=1&to=1000` -> 422; `from=1&to=500` -> 200 with 500 rows; history without `limit` on a record with 300 versions returns 200 versions; a computed facet over 6,000 rows -> 422, over 100 -> 200.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement and document.**
- [x] **Step 4: Run `Modules/Core/tests/Feature/Crud Modules/Core/tests/Feature/Api`, expect PASS. Pint, commit in `Modules/Core`.**

### Task 23: vector candidates as a subquery

**Files:**
- Modify: `Modules/Core/app/Search/Engines/DatabaseEngine.php:509,607,663` (`whereIn('model_id', $this->constrainedVectorCandidateQuery($builder)->select($keyColumn))`)
- Test: extend `Modules/Core/tests/Feature/Search/DatabaseEngineSQLiteVectorSearchTest.php`

- [x] **Step 1: Write the failing test**: with 2,000 candidates the search query log contains no statement with more than 50 bind placeholders, and the result set equals the one of the previous implementation on the fixture (snapshot the ids before the change in the test's first run; keep as the expected list).
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run the test file, expect PASS. Pint, commit in `Modules/Core`.**

### Task 24: reports aggregate in SQL

**Files:**
- Modify: `Modules/CRM/app/Services/SalesPipelineService.php:55-125` (one `groupBy('status')` query with `COUNT(*)`, `SUM(expected_value_doc)`, `SUM(expected_value_local)`, and conditional sums for the won range and lost count through `selectRaw` with portable `CASE WHEN`; the `opportunityProvider` closure seam stays for tests)
- Modify: `Modules/MES/app/Services/OeeCalculatorService.php:164-190` (`whereIn('production_order_id', fn (Builder $q) => $q->select('production_order_id')->from(...)->where('work_center_id', ...))` plus the `checked_at` range)
- Test: `Modules/CRM/tests/Feature/Services/SalesPipelineAggregatesTest.php`, `Modules/MES/tests/Feature/Services/OeeQualitySubqueryTest.php`

- [x] **Step 1: Write the failing tests**: golden output: build 40 opportunities across statuses and dates, capture the current `SalesPipelineService` report array in the test as the expected value, assert the new implementation returns it with `query_count <= 2` (via `measured_call`); OEE quality for a work center with 3,000 historical operations runs no query with more than 50 placeholders and returns the same ratio.
- [x] **Step 2: Run, expect FAIL** (query count)
- [x] **Step 3: Implement.** Money sums: keep the string formatting the report returns today; sum in SQL, format once.
- [x] **Step 4: Run both test files and the two services' existing tests, expect PASS. Pint, commit in `Modules/CRM`, `Modules/MES`.**

### Task 25: ERP pages and Core media gallery bounded

**Files:**
- Modify: `Modules/ERP/app/Filament/Pages/StockValuationPage.php:33,83`, `Modules/ERP/app/Services/Reporting/StockValuationService.php:47-78` (`paginate(config('erp.reports.page_size', 100))` for the screen; CSV export through `lazyById(1000)` into a streamed download)
- Modify: `Modules/ERP/app/Filament/Pages/BankReconciliationPage.php:198-216`, `Modules/ERP/app/Services/Banking/BankReconciliationService.php:153-179` (`suggestionsFor(Collection $lines): array` computing candidates for all unmatched lines in one payments query keyed by line id)
- Modify: `Modules/Core/app/Filament/Resources/Media/Tables/MediaTable.php:55-88` (options cached `core.filament.tabs_counts_ttl_seconds`, as the Permissions table does)
- Modify: `Modules/ERP/config/config.php` (`reports.page_size`), `Modules/ERP/README.md`
- Test: `Modules/ERP/tests/Feature/Reporting/StockValuationPaginationTest.php`, `Modules/ERP/tests/Feature/Banking/ReconciliationSuggestionsBatchTest.php`, `Modules/Core/tests/Feature/Filament/MediaTableOptionsCacheTest.php`

- [x] **Step 1: Write the failing tests**: 250 stock levels -> page has 100 rows and the CSV has 250 lines with the same totals as before; 25 unmatched lines -> `suggestionsFor` runs at most 3 queries and returns the same suggestions as 25 calls of the current per-line method; two renders of the media table options run 1 `distinct` query set.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run, expect PASS. Pint, commit in `Modules/ERP`, `Modules/Core`.**

### Task 26: SAO board, CMS tag graph, AI conversation bounded

**Files:**
- Modify: `Modules/SAO/app/Services/TicketBoardService.php:26` (per column `limit(config('sao.board.max_cards_per_column', 100))` plus a `total` count), `Modules/SAO/app/Filament/Pages/TicketBoard.php:119` and `resources/views/filament/pages/ticket-board.blade.php:29` (transitions resolved once per `(ticket type id, status)` through `TicketBoardService::transitionsByTypeAndStatus(Project $project): array`, shown with a "N more" footer)
- Modify: `Modules/CMS/app/Services/Graph/TagCoOccurrenceService.php:30-95` (`Cache::lock`-guarded `remember` for `config('cms.graph.cache_ttl_seconds', 600)` keyed by `(minCoOccurrence, maxNodes)`; edges `limit(config('cms.graph.max_edges', 2000))`), `Modules/CMS/app/Http/Requests/TagGraphRequest.php:24` (`maxNodes` max 200)
- Modify: `Modules/AI/app/Http/Controllers/ChatController.php:82` (no `load('messages')`; the response carries `messages_url` for the paginated route)
- Modify: configs and READMEs of SAO and CMS for the new keys; `Modules/AI/docs/` API page for the conversation payload
- Test: `Modules/SAO/tests/Feature/Services/TicketBoardBoundedTest.php`, `Modules/CMS/tests/Feature/Graph/TagGraphCacheTest.php`, `Modules/AI/tests/Feature/Http/ConversationDetailWithoutMessagesTest.php`

- [x] **Step 1: Write the failing tests**: 150 open tickets in one status -> the column has 100 cards and `total` 150; rendering the page runs under 15 queries (`measured_call`); two graph requests with the same parameters run the aggregation once; `maxNodes=1000` -> 422; conversation detail of a 300-message conversation returns no `messages` key and runs no `ai_messages` query.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run, expect PASS. Pint, commit in `Modules/SAO`, `Modules/CMS`, `Modules/AI`.**

## Phase 4: indexes (T8)

Each task: one migration per module, guarded with `Schema::hasIndex` so a re-run is a no-op, portable through `Blueprint::index`. Expression indexes (`lower(name)`, JSON path) run only when `getDriverName() === 'pgsql'` or `mysql`, with the plain column index as the portable fallback. The redundant-index drops are `[-]` unless an `EXPLAIN` on a PostgreSQL development database with at least 100k rows shows the composite index serving the same plans; record the plans in the task summary.

### Task 27: Core, CMS and CRM indexes

**Files:**
- Create: `Modules/Core/database/migrations/2026_12_10_000300_add_version_history_indexes.php` (`core_versions_sets (root_table_ref)`, `core_versions (change_type, relation_path)`, `core_versions (created_at, id)` btree)
- Create: `Modules/CMS/database/migrations/2026_12_10_000300_add_contents_list_indexes.php` (`cms_contents (created_at, id)` btree named `cms_contents_created_at_id_idx`; `cms_tags_translations (locale, slug)` when missing)
- Create: `Modules/CRM/database/migrations/2026_12_10_000300_add_crm_name_indexes.php` (`crm_counterparties (name)`, `crm_contacts (name)`, `crm_leads (title)`, expression `lower(name)` on counterparties)
- Modify: `Modules/CMS/app/Filament/Resources/Tags/Tables/TagsTable.php:45-55` (default sort on the indexed translation join)
- Test: `Modules/Core/tests/Feature/Database/VersionHistoryIndexesTest.php`, `Modules/CMS/tests/Feature/Database/ContentsListIndexesTest.php`, `Modules/CRM/tests/Feature/Database/CrmNameIndexesTest.php`

- [x] **Step 1: Write the failing tests**: `Schema::hasIndex` for each named index.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Write the migrations; adjust the tag list sort.**
- [x] **Step 4: Run, expect PASS.**
- [x] **Step 5: `EXPLAIN` on PostgreSQL for the content list and the tag list; drop `cms_contents_validity_idx`, `cms_contents_translations_locale_idx`, the reversed `core_versions` morph index and `crm_counterparty_bank_accounts (counterparty_id)` only when the plans say so.**
- [x] **Step 6: Pint, commit in each module.**

### Task 28: ERP and MES indexes

**Files:**
- Create: `Modules/ERP/database/migrations/2026_12_10_000300_add_erp_reporting_indexes.php` (`erp_journal_entries (company_id, posted_at)`, `erp_stock_cost_layers (company_id, item_id, warehouse_id, qty_remaining)`, `erp_payments (company_id, direction, currency_doc, payment_date)`, `erp_e_invoice_submissions (provider_code, external_id)`, `(provider_code, status)`)
- Create: `Modules/MES/database/migrations/2026_12_10_000300_add_mes_time_window_indexes.php` (`mes_production_order_operations (work_center_id, actual_end_at)`, `(work_center_id, planned_start_at)`, `mes_machine_state_intervals (ended_at, work_center_id)`, `mes_machine_messages (received_at)`, `mes_unattributed_measurements (ts)`, `mes_machine_incidents (occurred_at)`, `mes_quality_checks (checked_at)`, `mes_lot_numbers (company_id, created_at)`)
- Test: `Modules/ERP/tests/Feature/Database/ErpReportingIndexesTest.php`, `Modules/MES/tests/Feature/Database/MesTimeWindowIndexesTest.php`

- [x] **Step 1-4** as Task 27.
- [x] **Step 5: Pint, commit in `Modules/ERP`, `Modules/MES`.**

### Task 29: AI, SAO indexes

**Files:**
- Create: `Modules/Core/database/migrations/2026_12_10_000400_add_model_embeddings_model_key_index.php` (`core_model_embeddings (model_key)`; the table is Core's)
- Create: `Modules/Core/database/migrations/2026_12_10_000500_add_media_content_hash_column.php` (real `content_hash` string column, indexed, backfilled from `custom_properties->content_hash`), with `Modules/AI/app/Observers/MediaAnalysisRefcountObserver.php:27` and `Modules/AI/app/Jobs/AnalyzeMediaJob.php:261` reading the column, and the media analysis writer filling it
- Create: `Modules/SAO/database/migrations/2026_12_10_000300_add_sao_sweep_indexes.php` (`sao_signal_occurrences (occurred_at)`, `sao_signals (state, ticket_id)`)
- Test: `Modules/Core/tests/Feature/Database/EmbeddingAndMediaIndexesTest.php`, `Modules/AI/tests/Feature/Media/MediaContentHashColumnTest.php`, `Modules/SAO/tests/Feature/Database/SaoSweepIndexesTest.php`

- [x] **Step 1: Write the failing tests**: `hasIndex` assertions; a media row with `custom_properties.content_hash` set before the migration has the column filled after it; the refcount observer finds it by column (query log has no `->>`/`json_extract`).
- [x] **Step 2-4** as Task 27.
- [x] **Step 5: Pint, commit in `Modules/Core`, `Modules/AI`, `Modules/SAO`.**

## Phase 5: asynchronous work and concurrency (T9, T10)

### Task 30: SAO webhook ingest queued and claimed first

**Files:**
- Create: `Modules/SAO/app/Jobs/ProcessWebhookDeliveryJob.php` (`ShouldBeUnique` by `IngestEvent` id, `$timeout = 300`, queue `default`), processing the stored items in chunks of 200 with rules and bindings loaded once per delivery
- Modify: `Modules/SAO/app/Http/Controllers/WebhookIngestController.php:55-66` (verify the signature, create the `IngestEvent` as `Received` with the raw body, dispatch, respond 202)
- Modify: `Modules/SAO/app/Ingest/DriverWebhookIngestService.php:117-160`, `DeployWebhookIngestService`, `CodeWebhookIngestService` (`ingest()` becomes `process(IngestEvent $event)` with the same per-item logic; dedupe is now the unique `(connection_id, delivery_id)` insert in the controller)
- Modify: `Modules/SAO/docs/` ingest page and `docs/rag/` SAO operator entry (202 contract, retry meaning)
- Test: `Modules/SAO/tests/Feature/Http/WebhookIngestQueuedTest.php`

- [x] **Step 1: Write the failing tests**: a POST returns 202 and leaves one `Received` event with no occurrence; `Queue::assertPushed` once; a redelivery with the same delivery id returns 202 and creates no second event or job; running the job yields the same signals and occurrences the synchronous path produced (reuse an existing ingest fixture and assert equal counts and group keys).
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run `Modules/SAO/tests/Feature/Http Modules/SAO/tests/Feature/Ingest`, expect PASS. Pint, commit in `Modules/SAO`.**

### Task 31: ERP e-invoice submission and bank import queued

**Files:**
- Create: `Modules/ERP/app/Jobs/SubmitEInvoiceJob.php` (`ShouldBeUnique` by submission id, `$timeout = 120`), `Modules/ERP/app/Jobs/ImportBankStatementJob.php` (`$timeout = 600`, chunked `insert` of 500 lines)
- Modify: `Modules/ERP/app/Services/EInvoice/EInvoiceSubmissionService.php:29-82` (the transaction only validates and creates the submission as `Queued`; the job calls `prepare` and `submit` and updates status), `Modules/ERP/app/Services/EInvoice/ArubaEInvoiceProvider.php:64,191` (`Http::timeout(config('erp.einvoice.http_timeout_seconds', 20))->connectTimeout(5)`), `Modules/ERP/app/Services/Banking/BankStatementImportService.php:36-95` (chunked), the Filament import action to dispatch the job
- Modify: `EInvoiceSubmissionStatus` enum (add `Queued`), `Modules/ERP/config/config.php`, `Modules/ERP/README.md`, `Modules/ERP/docs/` e-invoice page
- Test: `Modules/ERP/tests/Feature/EInvoice/SubmissionQueuedTest.php`, `Modules/ERP/tests/Feature/Banking/BankStatementImportJobTest.php`

- [x] **Step 1: Write the failing tests**: submitting creates a `Queued` row and pushes one job while the provider double is not called; running the job marks `Submitted` and stores `external_id`; a provider failure in the job leaves `Error` with the row intact; a 2,000-line statement imports with at most 5 insert statements and the same line totals.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run `Modules/ERP/tests/Feature/EInvoice Modules/ERP/tests/Feature/Banking`, expect PASS. Pint, commit in `Modules/ERP`.**

### Task 32: CMS preset migration and MES reprocessing queued

**Files:**
- Create: `Modules/CMS/app/Jobs/MigratePresetContentsJob.php` (updates by `chunkById(1000)`), `Modules/MES/app/Jobs/ReprocessMachineMessagesJob.php` (walks ids with `chunkById(500)` selecting `id, source_id`, bulk `update(['status' => pending])`, dispatches in order)
- Modify: `Modules/CMS/app/Filament/Resources/Presets/Tables/PresetsTable.php:48-51` (dispatch; visibility flag computed once per page through a `Collection` keyed by preset id), `Modules/Core/app/Models/Preset.php:155` (keep the method for the job), `Modules/MES/app/Machine/MachineMessageReprocessor.php:33-49` (dispatches the job), its callers at `EditMachineSource.php:47` and `MesDomainActionRegistrar.php:77`
- Test: `Modules/CMS/tests/Feature/Jobs/MigratePresetContentsJobTest.php`, `Modules/MES/tests/Feature/Jobs/ReprocessMachineMessagesJobTest.php`

- [x] **Step 1: Write the failing tests**: the table action pushes one job and runs no `update` in the request; the job migrates 2,500 contents with 3 update statements; rendering the presets table with 20 presets runs 1 `exists`-style query for visibility; reprocessing 1,200 messages pushes 1,200 `ProcessMachineMessageJob` in `received_at` order with 3 selects and 3 updates.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run, expect PASS. Pint, commit in `Modules/CMS`, `Modules/Core`, `Modules/MES`.**

### Task 33: assistant throttles and export by reference

**Files:**
- Modify: `Modules/AI/routes/web.php:17,43,44,50` (`throttle:assistant` per user) and `Modules/AI/app/Providers/RouteServiceProvider.php` or wherever the AI limiters are declared (`RateLimiter::for('assistant', fn (Request $r) => Limit::perMinute(config('ai.assistant.rate_per_minute', 20))->by($r->user()?->id ?? $r->ip()))`); an in-flight `Cache::lock("assistant:turn:{user}", 120)` around the turn in `AgentController::run` and `ChatController::streamMessage`/`insertMessage`, returning 429 when held
- Modify: `Modules/AI/app/Services/ContextualSuggestionService.php:75` (write the cooldown before the provider call)
- Modify: `Modules/AI/app/Services/Tools/CrudToolProvider.php:989-1040` (store the file on `Storage::disk(config('ai.assistant.export_disk', 'local'))` under `ai/exports/{user}/{uuid}.{ext}`, return `['path' => ..., 'filename' => ..., 'mime' => ..., 'rows' => n, 'truncated' => bool]`, no `contents`), and the surface that renders tool results so the user gets a download link (the module's reply builder; name it in the task summary)
- Modify: `Modules/AI/config/config.php`, `Modules/AI/README.md`, `Modules/AI/docs/` assistant page
- Test: `Modules/AI/tests/Feature/Http/AssistantThrottleTest.php`, `Modules/AI/tests/Feature/Tools/CrudExportByReferenceTest.php`

- [x] **Step 1: Write the failing tests**: the 21st agent call in a minute returns 429; a second call while the lock is held returns 429; a failing suggestion provider is called once in the cooldown window; the export tool result has no `contents` key, the stored file has the row count, and the result payload is under 2 KB.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run `Modules/AI/tests/Feature/Http Modules/AI/tests/Feature/Tools`, expect PASS. Pint, commit in `Modules/AI`.**

### Task 34: ERP and MES write ordering and counters

**Files:**
- Modify: `Modules/ERP/app/Services/Accounting/InvoicePostingService.php:91` (allocate the document number as the last statement before the outbox record), `Modules/ERP/app/Services/Accounting/DocumentNumberAllocator.php:31-46` (no `usleep` inside a caller's transaction: retry the outer transaction through `ConnectionScopedTransaction::run($model, $callback, attempts: 3)` and make `run()` accept `int $attempts = 1` forwarding to `DB::transaction`)
- Modify: `Modules/ERP/app/Services/Inventory/DeliveryNoteInventoryService.php:57-85` and `Modules/ERP/app/Services/Inventory/StockMovementService.php:239-247` (lock stock rows sorted by `(item_id, warehouse_id)`; `attempts: 3` on the transaction)
- Modify: `Modules/MES/app/Jobs/BackflushMaterialsJob.php:71-145` (consumption, movement and stock in one `ConnectionScopedTransaction::run` per line)
- Create: `Modules/MES/database/migrations/2026_12_10_000400_create_mes_lot_sequences_table.php`, `Modules/MES/app/Models/LotSequence.php`; modify `Modules/MES/app/Services/LotTracingService.php:28-43` to allocate from the locked row (`company_id`, `day`, `last_number`) as Task 1 does
- Test: `Modules/ERP/tests/Feature/Accounting/DocumentNumberAllocationOrderTest.php`, `Modules/ERP/tests/Feature/Inventory/StockLockOrderTest.php`, `Modules/MES/tests/Feature/Jobs/BackflushAtomicityTest.php`, `Modules/MES/tests/Feature/Services/LotCodeSequenceTest.php`

- [x] **Step 1: Write the failing tests**: the sequence row update is the last write before commit (query log order); two delivery notes with items `[A,B]` and `[B,A]` lock `A` then `B` in both (query log of `for update` statements, `->skip()` on SQLite since it emits no lock); a stock exception in backflush leaves no `MaterialConsumption` row; two lot codes allocated in one day are `0001`, `0002` and the sequence table has `last_number` 2.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run the ERP accounting and inventory suites and the MES jobs and services suites, expect PASS. Pint, commit in `Modules/ERP`, `Modules/MES`.**

### Task 35: CRM check-then-act paths and SAO rate limit before the lock

**Files:**
- Modify: `Modules/CRM/app/Models/Counterparty.php:115-138` (`Cache::lock("crm:counterparty:" . $normalizedIdentity, 10)->block(5, fn () => findByFiscalIdentity(...) ?? create(...))`), `Modules/ERP/app/Concerns/ProxiesCounterparty.php:247-251` (same lock key)
- Modify: `Modules/CRM/app/Services/LeadConversionService.php:36-50` (re-read with `lockForUpdate()` inside the transaction, status guard there), `Modules/CRM/app/Models/Pivot/Contactable.php:57-66` (demotion and save in one transaction with the counterparty row locked)
- Modify: `Modules/SAO/app/Ingest/SignalIngestService.php:85-100,270-285` (rate limit evaluated from `Cache::increment("sao:signal:{id}:{window}")` before the row lock; a capped delivery records a `Capped` `IngestEvent` outcome without payload, no occurrence)
- Modify: `Modules/SAO/docs/` ingest page (capped outcome), `Modules/CRM/docs/` where lead conversion is described
- Test: `Modules/CRM/tests/Feature/Models/CounterpartyFindOrCreateLockTest.php`, `Modules/CRM/tests/Feature/Services/LeadConversionLockedTest.php`, `Modules/SAO/tests/Feature/Ingest/SignalRateLimitBeforeLockTest.php`

- [x] **Step 1: Write the failing tests**: `attachOrCreate` twice for the same identity creates one counterparty even when the first lookup is stubbed to miss; converting a lead whose row was set to `converted` by a direct update between the guard and the transaction throws and creates no opportunity; the 1,001st occurrence of a signal in the window runs no `for update` and stores no payload, and `IngestEvent` outcome is `Capped`.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run, expect PASS. Pint, commit in `Modules/CRM`, `Modules/ERP`, `Modules/SAO`.**

## Phase 6: module pipelines (T11, T12, T13, T14)

### Task 36: MES samples written per batch

**Files:**
- Modify: `Modules/MES/app/Listeners/PartsCountRecorder.php:32-110`, `ProbeMeasurementRecorder.php:36-131`, `MachineStateRecorder.php:29-44` (one transaction per signal batch; previous and next rows read once per device with a window query; `insert()` of the batch; deltas in memory)
- Modify: `Modules/MES/app/Machine/OperationAttributor.php:95-125` (operation lookups memoized per `(order_ref, operation_ref)` for the batch, misses included)
- Modify: `Modules/MES/app/Services/OperationCountTally.php:21-73` (`increment` by the written deltas; keep `recount()` as the repair path called by the existing repair command)
- Test: `Modules/MES/tests/Feature/Machine/BatchRecordersTest.php`, `Modules/MES/tests/Feature/Services/OperationCountTallyIncrementalTest.php`

- [x] **Step 1: Write the failing tests**: a 500-sample count batch for one device runs at most 8 queries and yields the same rows, deltas and attribution as the current implementation (golden fixture captured before the change); a probe batch likewise; the tally after 3 batches equals a fresh `recount()`.
- [x] **Step 2: Run, expect FAIL** (about 1,500 queries)
- [x] **Step 3: Implement.**
- [x] **Step 4: Run `Modules/MES/tests/Feature/Machine Modules/MES/tests/Feature/Services`, expect PASS. Pint, commit in `Modules/MES`.**

### Task 37: MES rollup, sweeps, notifications and KPI N+1

**Files:**
- Modify: `Modules/MES/app/Machine/Process/RelationalProcessValueStore.php:104-143,336-349` (claim and delete marks in batches of 50 committed separately; skip the still-open minute; grouped rebuild queries)
- Modify: `Modules/MES/app/Console/MachineOpenStopsCommand.php:30-40`, `Modules/MES/app/Machine/MachineWatchdog.php:60-125` (preload signals and open intervals per device; touch only devices whose state changes; `chunkById`)
- Modify: `Modules/MES/app/Listeners/NotifyOutOfTolerance.php:34-42` (`Cache::add("mes:oot:{signal}:{characteristic}", 1, config('mes.quality.out_of_tolerance_notify_seconds', 600))` guard, as `NotifyMachineIncident` does)
- Modify: `Modules/MES/app/Services/DowntimeService.php:198-214`, `WorkCalendar.php:103-105`, `CapacityService.php:41-47,229-231`, `WorkCenterKpiMaterializer.php:41-43` (memoize weekly slots per calendar, `with('productionOrder')`, derive `overloaded` from the computed values)
- Modify: `Modules/MES/config/config.php`, `Modules/MES/README.md`
- Test: `Modules/MES/tests/Feature/Machine/ProcessRollupBatchesTest.php`, `Modules/MES/tests/Feature/Machine/WatchdogPreloadTest.php`, `Modules/MES/tests/Feature/Listeners/OutOfToleranceThrottleTest.php`, `Modules/MES/tests/Feature/Services/KpiMaterializerQueriesTest.php`

- [x] **Step 1: Write the failing tests**: 500 dirty buckets -> at least 10 commits (count `DB::listen` transaction boundaries) and the same rollup values; 200 devices, 5 silent -> the watchdog runs under 15 queries and updates 5; 50 out-of-tolerance samples of one signal -> 1 notification; materialising a work center with 100 downtimes runs under 20 queries and the same KPI values.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run, expect PASS. Pint, commit in `Modules/MES`.**

### Task 38: embedding model switch at corpus scale

**Files:**
- Modify: `Modules/AI/app/Ai/Embeddings/Switching/EmbeddingSwitchCorpus.php:120-180` (`progress(string $modelKey): array{total:int, done:int, pending: list<array{class:string, key:int|string}>}` counted with one aggregate per class joining `core_model_embeddings` on `model_key`, pending collected as ids only, at most `config('ai.features.embeddings.switch_dispatch_batch', 2000)` per round), `EmbeddingSwitchOrchestrator.php:177-195` (check `Queue::size` before `progress()`; dispatch from ids), `EmbeddingSwitchActivation.php:59` (delete previous rows by `chunkById(5000)`)
- Modify: `Modules/Core/app/Search/Support/PgvectorProfileIndex.php:109` (`CREATE INDEX CONCURRENTLY` when the connection is not inside a transaction, documented in the method)
- Modify: `Modules/AI/README.md` (the new key), `Modules/AI/docs/` switch page
- Test: `Modules/AI/tests/Feature/Embeddings/SwitchProgressAggregatesTest.php`, `Modules/AI/tests/Feature/Embeddings/SwitchActivationChunkedDeleteTest.php`

- [x] **Step 1: Write the failing tests**: 3,000 fixture records with 1,000 embedded for the target -> `progress()` returns `total` 3,000, `done` 1,000, `pending` 2,000 ids, under 10 queries and with no model hydrated (count `retrieved` events); the orchestrator with a non-empty queue runs no progress query; activation over 12,000 previous rows runs at least 3 delete statements.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.** The verifier that counts through hydration (`searchableCount`) uses the same aggregate.
- [x] **Step 4: Run `Modules/AI/tests/Feature/Embeddings`, expect PASS. Pint, commit in `Modules/AI`, `Modules/Core`.**

### Task 39: AI media size cap, batched translation, vector availability cache

**Files:**
- Modify: `Modules/AI/app/Ai/MediaAnalysis/Transcription/OpenAiTranscriber.php:34`, `Vision/NeuronVisionAnalyzer.php:52`, `Modules/AI/app/Jobs/AnalyzeMediaJob.php:180` (refuse files above `config('ai.media_analysis.max_bytes.{image|audio|video}')` with a recorded `skipped_too_large` outcome; attach streams, not strings, where the provider client accepts them)
- Modify: `Modules/AI/app/Jobs/TranslateModelJob.php:204,256` (collect strings per locale, call `TranslationService::translateBatch()` once per locale; `TranslationService::translateBatch` sends one provider request per batch of `config('ai.features.translations.batch_size', 40)`)
- Modify: `Modules/AI/app/Console/TranslateMissingCommand.php:97` (dispatch per chunk, no accumulation)
- Modify: `Modules/AI/app/Services/EmbeddingVectorSearchAvailability.php:49` (`Cache::remember("ai:vector:available:{key}", 300, ...)`, flushed by the switch activation)
- Modify: `Modules/AI/config/config.php`, `Modules/AI/README.md`
- Test: `Modules/AI/tests/Feature/Media/MediaSizeCapTest.php`, `Modules/AI/tests/Feature/Jobs/TranslateModelJobBatchesTest.php`, `Modules/AI/tests/Feature/Console/TranslateMissingStreamsTest.php`, `Modules/AI/tests/Feature/Search/VectorAvailabilityCacheTest.php`

- [x] **Step 1: Write the failing tests**: a 60 MB fake video is skipped with the outcome recorded and the provider double not called; a model with 12 fields and 3 locales makes 3 provider calls and stores the same translations as the per-field path (fake provider echoing input); `translate-missing` over 5,000 models dispatches 5,000 jobs with peak memory delta under 32 MB; two availability checks run one query.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run, expect PASS. Pint, commit in `Modules/AI`.**

### Task 40: SAO sync jobs bounded and resumable

**Files:**
- Modify: `Modules/SAO/app/Services/IssueSyncPoller.php:51` and the issues capability contract (`list(BindingContext $context, ?CarbonImmutable $updatedSince)`), `ProjectBinding` gains `issues_synced_until` (migration `2026_12_10_000400_add_issues_synced_until_to_sao_project_bindings.php`); GitHub, GitLab, Bitbucket and internal drivers pass the watermark (`since` / `updated_after`); links preloaded with tickets per page
- Modify: `Modules/SAO/app/Jobs/ImportTrackerHistoryJob.php:32`, `Modules/SAO/app/Services/TrackerImportService.php:53`, `IssueSyncService::upsertFromIssue` (one page per job, `ShouldBeUnique` by `ImportRun` id, self-redispatch with the next cursor, `$timeout = 120`; ticket and link created in one transaction; cutover only on `Completed`)
- Modify: `Modules/SAO/app/Services/FixPresenceService.php:46-64`, `Modules/SAO/app/Jobs/CheckFixPresenceJob.php` (only fixes of tickets open or closed within `config('sao.fix_presence.lookback_days', 90)`; one unique job per 50 refs; `RateLimited('sao-vcs')`; `RetentionService` prunes `sao_fix_presences` of superseded commits)
- Modify: `Modules/SAO/config/config.php`, `Modules/SAO/README.md`, `Modules/SAO/docs/` sync and import pages
- Test: `Modules/SAO/tests/Feature/Services/IssueSyncWatermarkTest.php`, `Modules/SAO/tests/Feature/Jobs/ImportTrackerHistoryPagedTest.php`, `Modules/SAO/tests/Feature/Services/FixPresenceBoundedTest.php`

- [x] **Step 1: Write the failing tests**: the second poll passes the first poll's end time to `list()` (fake driver records the argument) and runs 2 queries per page; killing the import after page 1 and re-dispatching resumes at page 2 with no duplicate ticket; a ticket closed 400 days ago is not checked, and 120 refs produce 3 jobs.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.** The drivers' conformance suites (`Modules/SAO/tests/...Conformance`) gain the `updatedSince` case.
- [x] **Step 4: Run `Modules/SAO/tests`, expect PASS. Pint, commit in `Modules/SAO`.**

### Task 41: SAO maintenance and reads

**Files:**
- Modify: `Modules/SAO/app/Services/RetentionService.php:122` (delete by `chunkById(5000)` on the key, loop until 0)
- Modify: `Modules/SAO/app/Console/RunClosureCommand.php:57`, `Modules/SAO/app/Services/ClosureCoordinator.php:37`, `ClosureApplicationService.php:56` (`chunkById(200)`, policies loaded once per project, context resolved once per ticket, no new audit when an open proposal with the same outcome exists)
- Modify: `Modules/SAO/app/Console/AutoOpenSignalTicketsCommand.php:48` (`chunkById`, ineligible projects filtered in SQL, default ticket type loaded once per project)
- Modify: `Modules/SAO/app/Drivers/External/GitHubDriver.php:389`, `GitLabDriver.php:340`, Bitbucket (tags cached per scan in the attribution service; commits whose ticket already has a shipped attribution skipped)
- Modify: `Modules/SAO/app/Services/SignalRecurrenceCommenter.php:64` (SQL aggregates: `count`, `min`, `max`, `distinct` limited to 10)
- Modify: `Modules/SAO/app/ApplicationContent/SaoApplicationContentRetrievalProvider.php:64,110` (lexical fallback only when the engine reports failure or degradation, never on an empty result)
- Test: `Modules/SAO/tests/Feature/Services/RetentionChunkedTest.php`, `Modules/SAO/tests/Feature/Console/RunClosureBoundedTest.php`, `Modules/SAO/tests/Feature/Console/AutoOpenChunkedTest.php`, `Modules/SAO/tests/Feature/Attribution/ReleaseAttributionTagsCachedTest.php`, `Modules/SAO/tests/Feature/Services/RecurrenceCommentAggregatesTest.php`, `Modules/SAO/tests/Feature/ApplicationContent/LexicalFallbackOnlyOnFailureTest.php`

- [x] **Step 1: Write the failing tests**: 12,000 aged occurrences -> at least 3 delete statements and 0 left; 300 open tickets with 2 policies -> under 40 queries and no duplicate audit on a second run; auto-open over 500 signals -> under 20 queries; 3 fixing commits -> 1 tags request; the recurrence comment runs 3 queries and loads no occurrence model; an empty engine result returns empty without a `like` query.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run `Modules/SAO/tests`, expect PASS. Pint, commit in `Modules/SAO`.**

### Task 42: CMS geocoding, comments and lists

**Files:**
- Modify: `Modules/CMS/app/Jobs/GeocodeLocationJob.php:50-55` (`RateLimited('nominatim')` middleware with `RateLimiter::for('nominatim', fn () => Limit::perSecond(1))` in the CMS provider; keep `ThrottlesExceptions`), `Modules/CMS/app/Services/NominatimService.php:140` (`Http::timeout(10)->connectTimeout(3)`), `Modules/CMS/app/Services/Contracts/AbstractGeocodingService.php:54` (a limited call releases the job instead of returning `null`)
- Modify: `Modules/CMS/app/Models/Comment.php:376-384` (read the loaded `translation`/`translations` relation first)
- Modify: `Modules/CMS/app/Filament/Resources/Contents/ContentResource.php:63-64` (drop `categories`, `contributors` from the table query `with`)
- Modify: `Modules/CMS/app/Jobs/ReindexTaggedContentsJob.php:45`, `Modules/CMS/app/Observers/TagTranslationObserver.php:47` (one `ShouldBeUnique` job per tag that dispatches range jobs sized `config('scout.chunk.searchable', 500)`, reusing `ReindexSearchRangeJob` from Task 11 with a tag constraint: add `?Closure $constraint` or a dedicated `ReindexTaggedContentsRangeJob`)
- Test: `Modules/CMS/tests/Feature/Jobs/GeocodeLocationJobRateLimitTest.php`, `Modules/CMS/tests/Feature/Models/CommentBodyUsesLoadedTranslationTest.php`, `Modules/CMS/tests/Feature/Filament/ContentsTableEagerLoadsTest.php`, `Modules/CMS/tests/Feature/Jobs/ReindexTaggedContentsFanOutTest.php`

- [x] **Step 1: Write the failing tests**: two geocode jobs in one second -> the second is released, not run; `NominatimService::httpOptions(): array` (new, public, used by every request the service builds through `Http::withOptions()`) returns `['timeout' => 10, 'connect_timeout' => 3]`; listing 25 comments runs 0 `cms_comments_translations` queries beyond the eager load; the contents table query log has no `cms_categories` or contributors query; renaming a tag in 3 locales pushes 1 parent job and the parent pushes `ceil(n / 500)` range jobs.
- [x] **Step 2: Run, expect FAIL**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run `Modules/CMS/tests/Feature`, expect PASS. Pint, commit in `Modules/CMS`.**

### Task 43: measurements the spec deferred to evidence

**Files:**
- Modify: `docs/superpowers/specs/2026-12-10-enterprise-performance-audit-design.md` ("Discarded" section gains the measured plans)

- [-] **Step 1: On a PostgreSQL development database seeded with at least 200k `crm_counterparties`, 200k `shop_products` and 500k `cms_contents` (use the factories through a one-off tinker loop, not committed), run `EXPLAIN (ANALYZE, BUFFERS)` for: the CRM counterparties table search (`lower(name) like '%x%'`), the ERP `PartyResource` default sort, the anonymous `/api/v1` product list with the seeded guest ACL.** — not run: it needs a PostgreSQL database seeded with 900k rows, and the developer database must not be written to; no disposable PostgreSQL instance exists in this workspace. The three plans stay open for a run on a throwaway database.
- [-] **Step 2: Record the plans and timings in the spec; open a follow-up plan only when a plan shows a sequential scan above 200 ms, naming the approach (search engine routing per `2026-07-14-portable-search-matching.md`, or one `EXISTS` per relation in `QueryBuilder.php:1128`).** — not run: it needs a PostgreSQL database seeded with 900k rows, and the developer database must not be written to; no disposable PostgreSQL instance exists in this workspace. The three plans stay open for a run on a throwaway database.
- [-] **Step 3: Commit the spec in the application repository.** — not run: it needs a PostgreSQL database seeded with 900k rows, and the developer database must not be written to; no disposable PostgreSQL instance exists in this workspace. The three plans stay open for a run on a throwaway database.

### Task 44: documentation, delivery status and release proposal

**Files:**
- Modify: each module's `README.md` and `docs/` touched above (verify the env var and config entries exist), `docs/rag/` operator and developer entries for: CRUD read caps, webhook 202 contract, e-invoice `Queued` status, MES queue connection default, Horizon supervisors
- Modify: `docs/superpowers/plans/INDEX.md`, `docs/superpowers/specs/INDEX.md` (one line each, name and what it covers, no status)
- Modify: this plan (`status: completed`, `## Delivery status (date): ...` with `**Documented in:**` naming the module docs; every `- [-]` with its reason)

- [-] **Step 1: `php artisan test --compact`, `composer test:type-coverage`, `vendor/bin/pint --test --format agent` on the touched files; fix what fails.** — partly run: Pint on every PHP file the branch adds or modifies; the full suite is left to CI by the user's instruction (each task ran its focused files and folders); the type-coverage gate cannot start (see Delivery status).
- [x] **Step 2: Run `php scripts/plan-status.php --open` and confirm this plan reads as complete.**
- [x] **Step 3: Write the delivery status and tick the front matter; commit module submodule bumps in the application repository.**
- [x] **Step 4: Ask the user whether to cut a release, with the level per affected target from `scripts/version.sh <target> --dry-run` at the stack root (Core, CMS, AI, CRM, ERP, MES, SAO, Shop and the application each have a version). Do not bump anything by hand.**
