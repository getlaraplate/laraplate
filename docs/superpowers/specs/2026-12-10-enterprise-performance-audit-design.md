# Enterprise performance audit: synthesis and priorities

**Status:** Draft (for review)
**Date:** 2026-12-10
**Scope:** `laraplate` application and every native module (Core, CMS, AI, CRM, ERP, MES, SAO, Shop); the stack's other repositories are out of scope
**Chosen approach:** fix the platform layers every module shares first (queues, limiters, session, boot, indexing), then the per-module hotspots, each change gated by a behavior test and a measurement, as in `2026-07-13-global-performance-optimization.md`

## How the findings were produced

Nine read-only audits ran in parallel on 2026-12-10, one per module plus one for the root application (`app/`, `bootstrap/`, `config/`, `database/`, `routes/`), each returning at most fifteen findings with `file:line`, evidence and a stated measurement status. The audits read code and the live PostgreSQL index list; nothing was timed or load-tested, and every finding below says `not measured` unless a figure is given. The two earlier performance plans (`2026-07-09`, `2026-07-13`) and `docs/filament-performance-recommendations.md` were used as the baseline: items they closed are reported only where the code shows them open again.

The synthesis then re-read the code behind every high-impact finding. The ones marked **verified** below were confirmed at the quoted lines; the ones marked **reported** were kept on the audit's evidence alone. Two claims are discarded (see "Discarded").

CI runs the suite on SQLite only (`.github/workflows/laravel.yml`, `phpunit.xml`), so a PostgreSQL-only failure is invisible to the tests today. That is the reason behind the first finding.

## Bugs, not optimizations

These stop or corrupt a business flow and go first, whatever their performance weight.

| # | Finding | Where | Status |
|---|---------|-------|--------|
| B1 | Posting an invoice with taxed lines fails on PostgreSQL: the VAT protocol number is read with `lockForUpdate()->max()`, and PostgreSQL rejects `FOR UPDATE` with an aggregate (`SQLSTATE 0A000`). | `Modules/ERP/app/Services/Accounting/VatRegisterService.php:103-108` | verified; the audit reproduced the SQL error with an equivalent `EXPLAIN` |
| B2 | Every stateful request runs Sanctum's `EnsureFrontendRequestsAreStateful` after the group has already run `EncryptCookies` and `StartSession`: the second decrypt voids the cookie, a new session id is issued, and the previous session stays stored and authenticated until its TTL. | `bootstrap/app.php:59` (`web`), `bootstrap/app.php:80` (`auth`) | verified structurally; the audit measured 1 -> 2 stored sessions with an in-process probe |
| B3 | Horizon supervises only `embeddings`, `indexing`, `embeddings-switch`, `embeddings-index`; jobs on `default`, `outbox`, `translations`, `media_analysis`, `geocoding`, `mes`, `mes-machine` have no consumer in the committed config, and `environments` names only `production` and `local`. | `config/horizon.php:183-270` | verified |
| B4 | The MQTT bridge reloads sources on one `MqttMessageRouter` instance while `MqttIngest` routes with another that never reloads (`MqttMessageRouter` is not a singleton; `MqttMessageHandler` is `bind`): a source added or changed after startup is dropped until restart. | `Modules/MES/app/Machine/Mqtt/MqttMessageRouter.php:120`, `MqttIngest.php:27`, `MachineBridge.php:63`, `MESServiceProvider.php:117` | verified |
| B5 | Redis `retry_after` (90 default, 180 in `.env.example`) is below job timeouts of 300 s (`GenerateEmbeddingsJob`, `TranslateModelJob`, `AnalyzeMediaJob`) and 900 s (switch): a running job is handed to a second worker, so paid provider calls run twice. | `config/queue.php:70`, `.env.example:75` | verified |
| B6 | The posting marker (`journal_entry_id`, `inventory_posted_at`) is assigned in memory inside the posting transaction and written by the model save after commit, so two concurrent posts of one invoice both pass the idempotency check. | `Modules/ERP/app/Services/Accounting/InvoicePostingService.php:50-55,120`, `InvoiceObserver.php:18` | verified by reading; race not reproduced |
| B7 | `ProcessMachineMessageJob` has `retryUntil` = dispatch + 2 h and is not unique, while the watchdog re-dispatches every message pending for more than 5 minutes once a minute: a backlog multiplies itself and anything older than 2 h fails unprocessed. | `Modules/MES/app/Jobs/ProcessMachineMessageJob.php:62`, `MachineWatchdog.php:172-179` | verified |
| B8 | `TranslateModelJob` combines `RateLimited('translations')` with `$tries = 3` and no `retryUntil`: a throttled release consumes an attempt, so bulk translation fails permanently after three releases. | `Modules/AI/app/Jobs/TranslateModelJob.php:32,60` | verified |

## Cross-cutting themes

Each theme is one workstream in the plan. The per-module findings it absorbs are listed with the audit that raised them.

### T1. Queue platform
B3, B5, plus: no schedule for `queue:prune-failed`, `queue:prune-batches`, `sanctum:prune-expired`, notification retention or `horizon:snapshot` (`routes/console.php` is empty; root #5); `failover` cache store falls back to `array`, which makes `onOneServer()` locks per process (`config/cache.php:97`; root #6); `ReindexSearchJob` is one job under the 120 s Scout timeout (Core #5); `ProcessImportSessionJob` is `$tries = 1`, no `$timeout`, on `default` (Core #6); `ImportTrackerHistoryJob` and `CheckFixPresenceJob` have no timeout and no uniqueness (SAO #6, #7). MES already documents that `mes-machine` "needs its own Horizon supervisor" (`Modules/MES/README.md:104`) while defaulting to the `database` connection, which Horizon cannot serve.

### T2. Rate limiters and retry semantics
The production `indexing` limiter keys its "per worker" 300/min limit on a constant, so every worker shares it and the 1200/min global limit is never reached (`Modules/Core/app/Providers/RouteServiceProvider.php:44`; Core #1). `GenerateEmbeddingsJob` is limited per job (10/min) with a 24 h `retryUntil`, so a backfill above about 14k records expires instead of draining (AI #2). B7 and B8 belong here.

### T3. Search indexing write path
Every save of a searchable model calls `ensureIndexesForModels()`, an uncached Elasticsearch `exists` round trip, before anything is queued (`Modules/Core/app/Search/Traits/Searchable.php:100`; Core #4). The Shop extender hook calls `$content->searchable()` on top of the Scout observer and not after commit (`ExtendsContentTrait.php:44`; Shop #3). `IssueSyncService` saves non-dirty tickets, which still fires `saved` and re-queues indexing and embeddings (SAO #5). `HasExtensions::extensionSearchDocument()` queries the extender per content (Shop #1). `MediaAnalysisSearchContributor` queries per media and per hook (AI #15). `ReindexTaggedContentsJob` is one unbounded job per changed translation (CMS #6).

### T4. Per-request boot cost
The settings overlay reads the name index plus one cache entry per group (17 groups, 406 rows locally, measured) and hydrates every row as a model on every request and job (`PerModelSettingResolver.php:74`; Core #2). `config/modules.php` has no `cache` block, so the module activator runs 4 queries per boot (measured; root #4). `LocaleContext::getAvailable()` globs `lang/` on every boot and once per indexed record (CMS #10). Command discovery and schedule registration run on web requests (Core #11). The per-row `retrieved` permission check uses `once()`, which hashes a backtrace per hydrated row (`HasValidations.php:190`, `PermissionExistenceMemo.php:36`; Core #7).

### T5. HTTP and session
B2, plus the 30 s Filament notification poll on a table indexed only on the morph pair (root #7) and CORS `max_age => 0` (root #8).

### T6. Unbounded Filament selects
One pattern across modules: a `Select` whose options are a whole table. CRM contact form counterparties (`ContactForm.php:35`), CRM lead conversion limited to the first 200 counterparties with no server search (`LeadsTable.php:72`, a functional bug), CMS comment `content`/`user` and contributor `user` relationship selects without `searchable()` (`CommentForm.php:23,26`, `ContributorForm.php:21`), ERP delivery note and goods receipt item, warehouse and order-line selects (`DeliveryNoteForm.php:58,77`, `GoodsReceiptForm.php:48,72`), SAO ticket reporter and assignee (`TicketForm.php:48,50`), Shop company select (`ProductForm.php:91`), Shop composition item labels resolved one query per row (`ProductForm.php:198,567`).

### T7. Unbounded reads in pages, reports and APIs
CRUD `pagination`, `limit`, `from`/`to` have no upper bound; a tree without a key, history without `limit`, and computed-field facets read everything (`ListRequest.php:34`, `CrudService.php:809,909,1509`; Core #3). `DatabaseEngine` plucks every vector candidate id into a `whereIn` (Core #9). CRM pipeline aggregates all opportunities in PHP through offset `lazy(500)` (CRM #2). ERP stock valuation holds the whole report in a Livewire property (ERP #6); bank reconciliation computes suggestions per line per render (ERP #4); trial balance and balance sheet scan the ledger with no `posted_at` index (ERP #7). SAO board loads every ticket of a project and runs about six queries per card (SAO #3). CMS tag graph aggregates the whole `cms_taggables` table per request with up to 1000 nodes (CMS #1). MES OEE plucks every order id of a work center into `whereIn` (MES #7). AI conversation detail loads every message (AI #14). Core media gallery runs three `SELECT DISTINCT` per render (Core #10).

### T8. Indexes
Checked against `pg_indexes`. Missing: CRM `crm_counterparties.name`, `crm_contacts.name`, `crm_leads.title`, `lower(name)`; CMS a btree on `cms_contents (created_at, id)` (the list sorts on `created_at`, which has only the BRIN `MigrateUtils::createDateIndex` creates), tag translation `(locale, slug)` order; MES `mes_production_order_operations (work_center_id, actual_end_at)` and `(work_center_id, planned_start_at)`, open `mes_machine_state_intervals`, telemetry default-sort columns; ERP `erp_journal_entries (company_id, posted_at)`, `erp_stock_cost_layers (..., qty_remaining)`, `erp_payments (company_id, direction, currency_doc, payment_date)`, `erp_e_invoice_submissions (provider_code, external_id)`; AI `core_model_embeddings.model_key`, media `custom_properties->content_hash`; Core `core_versions_sets.root_table_ref`, `core_versions (change_type, relation_path)`; SAO `sao_signal_occurrences.occurred_at`, `sao_signals.state`; notifications `(notifiable_type, notifiable_id, read_at, created_at)`. Redundant: `core_versions` reversed morph pair, CRM bank account `counterparty_id`, CMS validity and locale prefixes (drop after `EXPLAIN`).

### T9. Synchronous work that belongs in a queue
SAO webhook ingest processes the whole delivery in the request (`DriverWebhookIngestService.php:117`, also deploy and code; SAO #1). ERP e-invoice submission builds the XML and calls the provider inside a transaction holding the invoice lock (`EInvoiceSubmissionService.php:34-64`; ERP #5). ERP bank statement import inserts line by line in the request (ERP #15). CMS preset migration rewrites every content in the request (CMS #7). MES reprocessing walks a time range in the request (MES #8). AI assistant routes call the LLM synchronously with no throttle (`Modules/AI/routes/web.php:17,43,44`; AI #5). AI CRUD `export` returns the file base64 to the model (`CrudToolProvider.php:1034`; AI #6).

### T10. Concurrency correctness
B1, B4, B6, plus: document sequence locked early and held through the whole posting with sleeps inside the transaction (ERP #8); stock locks taken in line order with no deadlock retry (ERP #9); backflush consumption, movement and stock written without a common transaction (MES #13); lot code is `count() + 1` (`LotTracingService.php:33`; MES #14); counterparty find-or-create and primary-contact demotion are check-then-act (CRM #7, #9); lead conversion guards status outside the lock (CRM #8); SAO ingest dedupe commits the occurrence before recording the delivery (SAO #9); SAO rate limit counts the window under the row lock and still stores capped deliveries (`SignalIngestService.php:90,277`; SAO #2).

### T11. MES ingest throughput
Samples written one transaction each (MES #4); every count message re-sums the operation (MES #9); the rollup rebuilds 500 buckets inside the transaction that deleted their marks (MES #10); out-of-tolerance notifications are not throttled (MES #11); KPI materialisation has N+1 calendar and order loads (MES #12); the two every-minute sweeps scan unindexed history (MES #6).

### T12. AI pipelines
The switch `embeddings` phase walks the corpus every 5 s and keeps every pending model in memory (`EmbeddingSwitchOrchestrator.php:180`, `EmbeddingSwitchCorpus.php:174`; AI #1); media analysis reads whole files (AI #9); translation makes one provider call per field, component string and locale (AI #10); `model:translate-missing` accumulates all models (AI #11); the switch deletes previous rows in one statement (AI #13); `EmbeddingVectorSearchAvailability` runs an unindexed `exists` per search (AI #8).

### T13. SAO sync and background jobs
Issue poller restarts from page 1 every hour with no watermark (SAO #4); retention deletes in single statements (SAO #8); closure run loads every open ticket and always records a new audit (SAO #10); release attribution lists tags per fixing commit (SAO #12); recurrence comment loads every occurrence (SAO #13); the assistant retrieval falls back to `LIKE '%q%'` on any empty engine result (SAO #14); auto-open loads every eligible signal (SAO #11).

### T14. CMS specifics
Nominatim has no global rate limit and no HTTP timeout (CMS #5); `Comment::getTranslatableFieldValue` queries per row (CMS #9); the content list eager-loads `categories` and `contributors` that no column shows (CMS #11); tag list orders by a correlated subquery (CMS #8).

## Discarded

- CRM #3 and ERP #10 recommend trigram indexes for leading-wildcard `LIKE`. Kept as a measurement task, not a change: the right answer is to route free-text search through the search engine, which `2026-07-14-portable-search-matching.md` already covers; adding GIN indexes on `lower(column)` is a PostgreSQL-only commitment the project avoids.
- Shop #2 (ACL `whereHas` per validity condition on the anonymous product list) is plausible but unmeasured and touches the Core query builder's ACL semantics. It becomes an `EXPLAIN` task; no rewrite is planned until the plan shows a problem.
- Core "command discovery per boot" and CMS "lang glob" are kept (T4) but at low priority: fixed cost, small.

## Correctness items found in passing, not performance

Verify each separately before acting; none is in the plan.

- `User::observe(PurgeAssistantDataOfDeletedUserObserver::class)` is registered on `Modules\Core\Models\User` while auth uses `App\Models\User`; Eloquent events are per class (AI audit).
- A CRUD list request carrying only `limit` appears to yield `take(1)` (`ListRequestData::extractPagination` sets `page` without `from`/`to`) (AI audit).
- `extensionSearchDocument()` queries `Product` with the company scope active, so indexing under a different current company could omit the `extension` block (Shop audit).
- MES `filament.dashboard.mes_production` is a single cache key under the company scope (MES audit).
- MES BOM explosion has no cycle guard (MES audit).

## Priorities

Order by impact, then effort. P0 blocks a flow today; P1 breaks at enterprise volume; P2 costs money or capacity; P3 is hygiene.

- **P0:** B1, B2, B3, B4, B5, B6, B7, B8.
- **P1:** T2, T3 (Core #4, Shop #3, SAO #5), T6, T7 (Core #3, ERP #3, SAO #3, CMS #1), T9 (SAO #1, ERP #5, AI #6), T10 (ERP #8, #9; MES #13, #14), T12 (AI #1, #2).
- **P2:** T4, T8, T11, T13 (SAO #4, #7), T12 (AI #9, #10, #13), T3 (Shop #1, CMS #6), T7 (rest).
- **P3:** T5 (root #7, #8), T14, redundant indexes, Core #10, Core #11.

## Deferred (listed so nobody re-audits them)

ERP period balances for trial balance and balance sheet (L); queueing the whole assistant turn (L); MES batch ingest redesign beyond one transaction per signal batch (L); Shop variant sync bulk path (Shop #6); SAO `ReleaseHealthService`, `TimeToTruthService`, `TicketSearchService`, `OwnershipSuggestionCoordinator`, `IssueSyncService::push`, ERP `AgingReportService` and `CashBalanceService` have no production caller found and were not reported; a Horizon-independent worker inventory for deployments outside this repository.

## Plan

`docs/superpowers/plans/2026-12-10-enterprise-performance-hardening.md`.
