---
created_on: 2026-12-01
module: core, ai
status: completed
---
# Search query variants. Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax; tick each one when it finishes, in the same work block.

**Goal:** One search runs its own query plus a few variant queries, each as a separate keyword search, and fuses the lists by rank, so a person finds contents written with other words without the variants steering the results; off by default.

**Architecture:** Phase P2 of the spec. Core gets a second fusion level in `AdvancedSearchService`: the existing ensemble runs once for the original query and once per variant (keyword only), then a pure `VariantFusion` merges the lists with reciprocal rank fusion, the original weighing most, variant-only hits admitted only when an anchor scorer rates them pertinent to the original query, and a cap per variant. Variants come from the intent (`variants`), filled in `deep` by the AI intent parser, or are passed explicitly by a caller (the analysis of P6). Core stays AI-agnostic: the anchor scorer is a Core contract with a null default; AI binds one on the cross-encoder. Not in this plan: `CoreSearchStrategyResolver` reading variants from the variant table, since that table is built in P5; anchoring with the embedder, since the cross-encoder covers it and the embedder would cost one embedding per hit.

**Tech Stack:** PHP 8.5, Laravel 13, Pest, Neuron AI structured output. No new dependency.

**Spec:** `../specs/2026-11-27-search-variants-and-content-findability-design.md` (decisions 2 and 3, part P2). Prerequisite plan, closed: `2026-11-27-search-eligibility-tags-registry.md`.


## Delivery status (2026-12-01): shipped off by default

**Documented in:** `Modules/Core/docs/rag/SEARCH_RETRIEVAL_PIPELINE.md`, `Modules/Core/docs/rag/search-registry-privacy-review.md`, `Modules/AI/docs/SEARCH_AND_TRANSLATION.md`, `Modules/AI/docs/rag/MODULE.md`.

Tests: the plan's test files pass together (104 tests); Core Unit, Integration and Feature Search plus AI Integration pass (1259 passed, 12 skipped). Type coverage 100.0%, measured with a phpunit.xml without the modules absent from the cloud container (CRM, ERP, MES, SAO, Shop). PHPStan on the changed files adds no error.

Divergences from the plan:
- Task 5, flow step 4: the scorer is probed with an empty hit list before any variant search. No scorer means no variant runs and the search is the original alone; a scorer that fails on the real hits returns the original unfused. The `IVariantAnchorScorer` contract says an empty list is answered with `[]` when available, `null` when not, and the AI scorer answers `null` when no rerank server is configured.
- Task 3 and 5: the per-variant cap applies to each page-sized chunk of the result (`VariantFusion::fuse()` takes `$pageSize`), not to the whole window.
- Final review: the fusion runs at a fixed depth, new setting `search.variants.depth` (30). Variants are fetched once at that depth, the original at `max(depth, page × perPage)`; the fused head comes first, then the rest of the original in its own order. Pages never repeat or lose a hit, and anchor scoring covers at most `maxVariants × depth` hits. Beyond `depth`, the order inherits the existing sensitivity of the ensemble window to the page asked, as plain search does.
- Task 1: the pipeline doc also stated the approval as pending; both docs now state it.
- Task 4: the binding test is an Integration test; after Task 7 it checks the Core default through `SearchServiceProvider` alone.

Not built here:
- The on/off evaluation: it needs a caller that produces variants, a `deep` search with the intent model or the analysis of P6. `search.variants.enabled` stays off until it is run.
- Variants for `fast` search from the variant table (phase P5), and anchoring with the embedder.

## Global Constraints

- Variants, not expansion: a variant is a separate query with its own matching rules; the original query always runs and weighs most; variants add candidates, never replace (decision 2).
- Anchoring: a hit found only by a variant enters only if it scores above a threshold against the original query; with no scorer available, variants do not run and the search is the original alone (decision 3).
- A cap per variant: no variant fills more than a set share of a page (decision 3).
- Transparency: `meta` names the variants run and, per hit, the queries that found it (decision 3).
- Variants run keyword only; the vector runs on the original query only (P2).
- The date interval is chosen once on the original query and applied to every variant (P2).
- The quality retry runs only after fusion, when the fused result is still poor (P2).
- A request counts once for `SearchCostGuard`, whatever the number of variants (P2).
- Ships off: `search.variants.enabled` is `false` (P2, decision 3 evaluation gate).
- Explicit variants passed by a caller (the analysis of P6) run with the caller's own options, independent of `search.variants.enabled` (spec section 11, call 5).
- Core stays AI-agnostic: Core defines contracts with null implementations; AI binds the real ones (decision 12).
- Tests live in the owning module's `tests/`; classes for tests go in `tests/Stubs/`. Type coverage stays at 100 (`composer test:type-coverage`). Pint from the laraplate root on explicit files.

## Review Focus

1. A variant equal to the original query, or to another variant, up to case and spaces, is not run twice (Task 2, `VariantFusion` and Task 5 dedupe test).
2. A variant whose search throws, or returns nothing, leaves the original results intact and notes a degradation (Task 5).
3. With no rerank server configured, the AI scorer answers "unavailable", variants are skipped with a reason in `meta`, and nothing fails (Tasks 5 and 7).
4. Page 2 of a search with variants holds no hit of page 1 and the hits continue in fused order (Task 5).
5. A hit found by the original and by a variant appears once, its `found_by` listing both queries, and the cap does not count it against the variant (Task 3).

---

### Task 1: Record the owner's approval of the search registry

**Files:**
- Modify: `Modules/Core/docs/rag/search-registry-privacy-review.md` (line 3, the status sentence)
- Modify: `Modules/Core/docs/rag/SEARCH_RETRIEVAL_PIPELINE.md` (the registry section, wherever it says the registry waits for approval)

- [x] **Step 1:** Replace "Status: Pending owner approval. The registry stays off until approved." with "Status: Approved by the owner on 2026-12-01. The registry is turned on per installation with the `search.registry.enabled` setting." Keep the rest of the sentence.
- [x] **Step 2:** In the pipeline doc, change any "pending approval" wording to the same fact.
- [x] **Step 3:** Run `php artisan test --compact --filter=CoreRagModuleDocumentation`. Expected: PASS.
- [x] **Step 4:** Commit in `Modules/Core`: `docs(search): record the owner's approval of the search registry`.

### Task 2: Variant DTOs, options and the intent shape (Core)

**Files:**
- Create: `Modules/Core/app/Search/DTOs/QueryVariant.php`
- Create: `Modules/Core/app/Search/DTOs/VariantFusionOptions.php`
- Modify: `Modules/Core/app/Search/Contracts/IQueryIntentParser.php` (docblock of the returned shape)
- Modify: `Modules/Core/app/Search/Services/SimpleQueryIntentParser.php` (`parse()` returns `'variants' => []`)
- Modify: `Modules/Core/database/seeders/CoreDatabaseSeeder.php` (six settings beside the other `search.*` ones)
- Test: `Modules/Core/tests/Unit/Search/QueryVariantTest.php`, `Modules/Core/tests/Integration/Search/SimpleQueryIntentParserTest.php` (existing file)

**Interfaces:**
- Produces:
  - `final readonly class QueryVariant { __construct(public string $query, public string $source) }` with `public static function listFrom(mixed $raw, string $original, int $max): list<QueryVariant>`: reads `list<array{query: string, source?: string}>` (a missing source becomes `'unknown'`), trims, drops empty queries, drops a query equal to `$original` or to an earlier one after `mb_strtolower` and whitespace collapse, keeps at most `$max`.
  - `final readonly class VariantFusionOptions { __construct(public bool $enabled, public int $maxVariants, public float $originalWeight, public float $variantWeight, public float $perVariantCap, public float $anchorThreshold) }` with `public static function fromConfig(): self` reading `core.search.variants.enabled` (false), `core.search.variants.max` (3), `core.search.variants.original_weight` (1.0), `core.search.variants.variant_weight` (0.5), `core.search.variants.per_variant_cap` (0.3), `core.search.variants.anchor_threshold` (0.5), each numeric-checked with that default.
  - Intent shape documented in `IQueryIntentParser`: `variants?: list<array{query: string, source: string}>`; source values used in this plan: `model`, `expansion`, `caller`.
  - Seeded settings, group `search`: `search.variants.enabled` false (Boolean), `search.variants.max` 3 (Integer), `search.variants.original_weight` 1.0 (Float), `search.variants.variant_weight` 0.5 (Float), `search.variants.per_variant_cap` 0.3 (Float), `search.variants.anchor_threshold` 0.5 (Float), each with a one-line description.

- [x] **Step 1: Write the failing tests:**
  - `QueryVariant::listFrom([['query' => ' E-bike ', 'source' => 'model'], ['query' => 'bici elettrica'], ['query' => 'e-bike'], ['query' => ''], ['query' => 'pedalata assistita', 'source' => 'model']], 'Bici  Elettrica', 3)` gives queries `['E-bike', 'pedalata assistita']`, sources `['model', 'model']`;
  - `listFrom('not a list', 'x', 3)` is `[]`; `listFrom` with five distinct queries and max 2 keeps the first two;
  - `VariantFusionOptions::fromConfig()` with no config gives `false, 3, 1.0, 0.5, 0.3, 0.5`; with `core.search.variants.max` set to `'4'` gives 4;
  - `SimpleQueryIntentParser::parse('bici elettrica')['variants']` is `[]`.
- [x] **Step 2: Run and see them fail:** `php artisan test --compact Modules/Core/tests/Unit/Search/QueryVariantTest.php` and the parser test.
- [x] **Step 3: Implement** the two DTOs, the parser line, the docblock and the settings.
- [x] **Step 4: Run again.** Expected: PASS.
- [x] **Step 5: Pint and commit** in `Modules/Core`: `feat(search): add query variants and their fusion options`.

### Task 3: VariantFusion, the second fusion level (Core)

**Files:**
- Create: `Modules/Core/app/Search/Services/VariantFusion.php`
- Test: `Modules/Core/tests/Unit/Search/VariantFusionTest.php`

**Interfaces:**
- Consumes: `QueryVariant`, `VariantFusionOptions` (Task 2).
- Produces: `final class VariantFusion` with
  `public static function fuse(list<array{id: string, score: float, source: array<string, mixed>, ...}> $original, string $originalQuery, array<int, array{variant: QueryVariant, hits: list<array{id: string, score: float, source: array<string, mixed>, ...}>}> $variants, array<string, float> $anchorScores, VariantFusionOptions $options, int $limit, int $rrfK): array{hits: list<array<string, mixed>>, admitted: array<int, int>}`.
  - Rank of a hit in a list is its 1-based position. Fused score of a document: `originalWeight / (rrfK + rank_in_original)` when in the original, plus `variantWeight / (rrfK + rank_in_variant)` for each variant list that holds it.
  - A document in the original list is always kept. A document only in variant lists is a candidate only when `$anchorScores[id] >= anchorThreshold`; a missing score means not anchored.
  - Each variant-only document is attributed to the variant where it ranks best. Walking the fused order, a variant-only document is admitted while its variant has admitted fewer than `max(1, (int) floor(perVariantCap * $limit))` documents; otherwise it is skipped.
  - The result holds the first `$limit` admitted documents in fused order. Each keeps the `source`, `raw_score` and `score_details` of its first appearance (original first), gets `score` = the fused score rounded to 6 places, and `score_details['found_by']` = the list of queries that found it, original query first, then variant queries in variant order, and `score_details['variant_fusion']` = `['original_rank' => int|null, 'variant_ranks' => array<string, int>, 'anchor' => float|null]`.
  - `admitted` maps each variant index to the number of its variant-only documents in the result.

- [x] **Step 1: Write the failing tests** (rrfK 60, options weights 1.0 and 0.5, cap 0.3, threshold 0.5, limit 10 unless stated):
  - original `[a, b, c]`, one variant `[c, d]`, anchors `['d' => 0.9]`: ids `[a, b, c, d]` in an order where `c` outranks `b` only if its summed score is higher (assert exact scores: `a = 1/61`, `b = 1/62`, `c = 1/63 + 0.5/61`, `d = 0.5/62`), `found_by` of `c` is `['orig', 'var1']`, `d` is `['var1']`;
  - same with anchors `['d' => 0.2]`: `d` absent;
  - same with no anchor for `d`: `d` absent;
  - cap: limit 10, cap 0.3, one variant with 5 anchored variant-only docs: exactly 3 admitted, `admitted[0] === 3`;
  - a document found by two variants is attributed to the variant with the better rank and counted once;
  - a document in the original and in a variant does not count against the cap;
  - `$limit` 2 returns 2 hits; empty variants return the original order with `found_by` `['orig']` and original scores replaced by fused scores.
- [x] **Step 2: Run and see them fail:** `php artisan test --compact Modules/Core/tests/Unit/Search/VariantFusionTest.php`.
- [x] **Step 3: Implement** `VariantFusion::fuse()`.
- [x] **Step 4: Run again.** Expected: PASS.
- [x] **Step 5: Pint and commit** in `Modules/Core`: `feat(search): fuse query variants by rank with anchoring and a cap`.

### Task 4: Anchor scorer contract and shared reranker texts (Core)

**Files:**
- Create: `Modules/Core/app/Search/Contracts/IVariantAnchorScorer.php`
- Create: `Modules/Core/app/Search/Services/NullVariantAnchorScorer.php`
- Create: `Modules/Core/app/Search/Support/RerankerTexts.php`
- Modify: `Modules/Core/app/Search/Services/EnsembleSearchService.php` (`rerankTopK()` takes its texts from `RerankerTexts`; behaviour unchanged)
- Modify: `Modules/Core/app/Providers/SearchServiceProvider.php` (`singletonIf(IVariantAnchorScorer::class, NullVariantAnchorScorer::class)`)
- Test: `Modules/Core/tests/Unit/Search/RerankerTextsTest.php`, `Modules/Core/tests/Unit/Search/NullVariantAnchorScorerTest.php`

**Interfaces:**
- Produces:
  - `interface IVariantAnchorScorer { public function score(Model $model, string $query, array $hits): ?array; }` — `$hits` is `list<array{id: string, source: array<string, mixed>, ...}>`; returns `array<string, float>` in `[0, 1]` keyed by hit id, or `null` when no scorer is available. Documented as: must not throw for an unavailable backend; return null instead.
  - `final readonly class NullVariantAnchorScorer implements IVariantAnchorScorer`: always `null`.
  - `final class RerankerTexts { public static function forHits(Model $model, array $hits, string $locale): array<string, string> }`: the texts `rerankTopK()` uses today, by hit id: `IProvidesRerankerText::rerankerTexts()` when the model implements it, else title/name plus body/content/description from `source`, trimmed; ids with no text left out.

- [x] **Step 1: Write the failing tests:** `RerankerTextsTest` with `FusionFixtureTranslatedSearchModel` (texts from `rerankerTexts()`) and a plain fixture model (texts from `source`), an id with no text absent; `NullVariantAnchorScorerTest`: `score()` returns `null`; the container resolves `IVariantAnchorScorer` to `NullVariantAnchorScorer` when nothing else is bound.
- [x] **Step 2: Run and see them fail.**
- [x] **Step 3: Implement**, moving the text-building code out of `EnsembleSearchService` without changing what it sends.
- [x] **Step 4: Run** the new tests and the existing reranking tests: `php artisan test --compact Modules/Core/tests/Unit/Search Modules/Core/tests/Integration/Search/EnsembleSearchServiceTest.php`. Expected: PASS.
- [x] **Step 5: Pint and commit** in `Modules/Core`: `feat(search): add the variant anchor scorer contract and share reranker texts`.

### Task 5: Run the variants in AdvancedSearchService (Core)

**Files:**
- Modify: `Modules/Core/app/Search/Services/AdvancedSearchService.php`
- Modify: `Modules/Core/app/Search/Support/SearchDegradations.php` (two new reasons)
- Modify: `Modules/Core/docs/rag/SEARCH_RETRIEVAL_PIPELINE.md` (new section "Query variants")
- Test: `Modules/Core/tests/Integration/Search/AdvancedSearchVariantsTest.php`

**Interfaces:**
- Consumes: Tasks 2 to 4; `EnsembleSearchService::search()`; `SearchQueryAnalyzer::withoutRequestWords()`; `config('search.ensemble.rrf_k', 60)`.
- Produces:
  - `AdvancedSearchService::search()` gains two trailing optional parameters: `?array $variants = null` (`list<QueryVariant>`, explicit variants of a caller) and `?VariantFusionOptions $variantOptions = null`. Explicit variants run with `$variantOptions ?? VariantFusionOptions::fromConfig()` and ignore `enabled` (they are the caller's own switch). Otherwise variants come from `$intent['variants']` through `QueryVariant::listFrom(..., $query, $options->maxVariants)` and run only when `VariantFusionOptions::fromConfig()->enabled`.
  - With intent variants enabled, the keyword search uses the user's own query; an `expanded` query that differs from it becomes one more variant with source `expansion`, instead of replacing it. With variants off, `expanded` keeps its current role.
  - New degradation reasons: `SearchDegradations::VARIANTS_UNANCHORED = 'variants_unanchored'`, `SearchDegradations::VARIANT_FAILED = 'variant_failed'`.
  - `meta['search']['variants']` = `list<array{query: string, source: string, hits: int, admitted: int}>` when variants were considered; `meta['search']['variants_skipped']` = `'unanchored'` when the scorer returned null, absent otherwise.

Flow decided here, in order, when at least one variant is to run:
1. The original runs as today, but asks the ensemble for page 1 and `page * perPage` hits (the window), so the fusion sees whole lists.
2. `searchWithDates()` also returns the filters of the attempt it applied; every variant runs with those filters, never its own date attempts.
3. Each variant runs through the ensemble with a copy of the plan where `retrieval.use_vector` and `ranking.use_reranker` are `false` and `retrieval.use_fulltext` is `true`, query `withoutRequestWords($variant->query)`, its own `TextMatchOptions`, page 1 and the same window. A variant that throws is logged, noted `VARIANT_FAILED`, and counts as an empty list.
4. The anchor scorer receives the user's original query and the variant-only hits; `null` means no variant-only hit is admitted, `variants_skipped` is `'unanchored'` and `VARIANTS_UNANCHORED` is noted.
5. `VariantFusion::fuse()` merges, `$limit` = the window; the result is sliced to the requested page; `total` = `max(original total, count of fused hits)`; `totalPages` recomputed.
6. The quality retry evaluates the fused hits; a retry reruns the original only, then fusion runs again with the variant lists already fetched.
7. Nothing in the variant path touches `SearchCostGuard`.

- [x] **Step 1: Write the failing tests**, with a Mockery `EnsembleSearchService` recording calls (as in `AdvancedSearchRetryTest.php`), `FixedSearchStrategyResolver` with an intent parser stub in `tests/Stubs/Search/` that returns given variants, and a bound fake `IVariantAnchorScorer` stub in `tests/Stubs/Search/`:
  - setting off and intent variants present: one ensemble call, no `meta.search.variants`;
  - setting on, two variants, scorer rates every hit 0.9: three ensemble calls; variant calls have `use_vector` false and `use_reranker` false; hits carry `found_by`; `meta.search.variants` has two entries with their counts;
  - scorer returns null: variant-only hits absent, `variants_skipped` is `'unanchored'`, `degraded_reason` names `variants_unanchored`;
  - a variant whose ensemble call throws: original hits returned, `variant_failed` noted, no exception;
  - variant equal to the query up to case: not run;
  - page 2 with `perPage` 2: no id of page 1, order continues the fused order;
  - explicit `$variants` with options `enabled: false`: they still run;
  - setting on and an intent `expanded` different from the query: the keyword search gets the user's query and the expansion runs as a variant with source `expansion`;
  - a date filter applied on the original: every variant call receives the same filters.
- [x] **Step 2: Run and see them fail:** `php artisan test --compact Modules/Core/tests/Integration/Search/AdvancedSearchVariantsTest.php`.
- [x] **Step 3: Implement** the flow above.
- [x] **Step 4: Run the new file and the search folder:** `php artisan test --compact Modules/Core/tests/Integration/Search Modules/Core/tests/Feature/Search`. Expected: PASS.
- [x] **Step 5: Document** "Query variants" in the pipeline doc: purpose, where variants come from, the protections (original weight, anchoring, cap, transparency), the six settings and their defaults, the meta keys, that it ships off and is turned on after an on/off comparison.
- [x] **Step 6: Pint and commit** in `Modules/Core`: `feat(search): run query variants as a second fusion level`.

### Task 6: The AI intent parser proposes variants (AI)

**Files:**
- Modify: `Modules/AI/app/Data/Search/SearchIntentData.php` (new property `variants`)
- Modify: `Modules/AI/app/Services/LlmSearchService.php` (`extractSearchIntent()` return shape and `getIntentExtractionSystemPrompt()`)
- Modify: `Modules/AI/app/Services/LlmQueryIntentParser.php` (`parse()` adds `variants`)
- Test: `Modules/AI/tests/Integration/LlmSearchServiceTest.php`, `Modules/AI/tests/Integration/LlmQueryIntentParserTest.php`

**Interfaces:**
- Consumes: the intent shape of Task 2.
- Produces:
  - `SearchIntentData::$variants`: `list<string>`, default `[]`, declared like `$keywords` for structured output.
  - `extractSearchIntent()` returns `variants: list<string>` (trimmed, non-empty strings only; `[]` on failure).
  - Prompt rule added: "variants: up to 3 short alternative keyword queries in the language of the query, naming related people, places, organizations, events or synonyms the person did not write; never a reformulation of the same words; empty when none fits."
  - `LlmQueryIntentParser::parse()` returns `'variants' => list<array{query: string, source: 'model'}>` built from it.

- [x] **Step 1: Write the failing tests:** a scripted model answer with `variants: ["Teheran", "Stretto di Hormuz"]` gives those two strings from `extractSearchIntent()`; an answer without `variants` gives `[]`; a failing agent gives `[]`; `LlmQueryIntentParser::parse()` maps them to `[['query' => 'Teheran', 'source' => 'model'], ...]`.
- [x] **Step 2: Run and see them fail:** `php artisan test --compact Modules/AI/tests/Integration/LlmSearchServiceTest.php Modules/AI/tests/Integration/LlmQueryIntentParserTest.php`.
- [x] **Step 3: Implement.**
- [x] **Step 4: Run again.** Expected: PASS.
- [x] **Step 5: Pint and commit** in `Modules/AI`: `feat(search): let the intent parser propose query variants`.

### Task 7: Anchor scorer on the cross-encoder (AI)

**Files:**
- Create: `Modules/AI/app/Search/RerankerVariantAnchorScorer.php`
- Modify: `Modules/AI/app/Providers/AIServiceProvider.php` (bind `IVariantAnchorScorer` to it)
- Modify: the AI search documentation (`Modules/AI/docs/SEARCH_AND_TRANSLATION.md`, and `Modules/AI/docs/rag/MODULE.md` where search is described)
- Test: `Modules/AI/tests/Integration/RerankerVariantAnchorScorerTest.php`

**Interfaces:**
- Consumes: `IVariantAnchorScorer`, `RerankerTexts::forHits()` (Task 4); `CrossEncoderService` through `IReranker::score()`.
- Produces: `final readonly class RerankerVariantAnchorScorer implements IVariantAnchorScorer` with constructor `(IReranker $reranker)` resolved to `CrossEncoderService`. `score()` builds pairs `['query' => $query, 'text' => <text>]` for the hits that have a text, in batches of at most 64, and returns their scores by id; hits without text are absent; any `Throwable` from the reranker returns `null` (logged once at notice level, no exception).

- [x] **Step 1: Write the failing tests** with a fake `IReranker` stub in `Modules/AI/tests/Stubs/`: scores returned by id; a hit with no text absent; 70 hits make two reranker calls; a reranker that throws gives `null`; the container resolves `IVariantAnchorScorer` to this class when the AI module is loaded.
- [x] **Step 2: Run and see them fail:** `php artisan test --compact Modules/AI/tests/Integration/RerankerVariantAnchorScorerTest.php`.
- [x] **Step 3: Implement** and bind.
- [x] **Step 4: Run again,** then `php artisan test --compact Modules/AI/tests/Integration Modules/Core/tests/Integration/Search`. Expected: PASS.
- [x] **Step 5: Document** in the AI docs: `deep` intent proposes variants, the cross-encoder anchors them, no rerank server means no variants.
- [x] **Step 6: Pint and commit** in `Modules/AI`: `feat(search): anchor query variants on the cross-encoder`.

### Task 8: Close the plan

**Files:**
- Modify: this plan (laraplate)

- [x] **Step 1:** Run every test file named in this plan in one call, then `composer test:type-coverage` (or the module equivalent the project uses), and record the results.
- [x] **Step 2:** Write `## Delivery status (date): ...` with divergences, the evaluation still to run (an on/off comparison needs a caller that produces variants: `deep` search or the analysis of P6), and `**Documented in:** Modules/Core/docs/rag/SEARCH_RETRIEVAL_PIPELINE.md, Modules/Core/docs/rag/search-registry-privacy-review.md, Modules/AI/docs/SEARCH_AND_TRANSLATION.md`; set `status: completed`.
- [x] **Step 3:** Commit the plan in laraplate with the submodule pointers of `Modules/Core` and `Modules/AI` moved to their new commits.
