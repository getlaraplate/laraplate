---
created_on: 2026-12-04
module: core, cms, ai
status: completed
---
# Perspective analysis in the in-app assistant. Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax; tick each one when it finishes, in the same work block.

**Goal:** When a person turns on analysis mode for one chat question, the assistant answers with one section per perspective (political, economic, social, ...), a comparison and a coverage summary, built from many more contents than a normal answer and citing only retrieved contents; off by default.

**Architecture:** Phase P6 of the spec. Left out: choosing configured perspectives with embeddings (the spec's optional first step; the planner call already does it). A backend pipeline in AI, started by an explicit `mode=analysis` on the chat request, never by the model on its own: a planner (one structured LLM call) picks or proposes perspectives and writes queries; for each perspective a retriever runs the queries through the application content source with the query variants of P2, keeps the contents above a floor against the person's question, and runs one coverage round from the entities (people, places, organizations, events) of the contents already found; a writer (one structured LLM call) writes the sections and the comparison from numbered evidence. Core gets three optional provider contracts (variant retrieval, evidence entities, analysis perspectives) next to `ProvidesPermissionModel`; the CMS provider implements them; the AI pipeline knows no perspective by name.

**Tech Stack:** PHP 8.5, Laravel 13, Pest, Neuron AI structured output. No new dependency.

**Spec:** `../specs/2026-11-27-search-variants-and-content-findability-design.md` (decisions 3, 4, 5, 12; part P6). Builds on `2026-12-01-search-query-variants.md` (P2, closed).

## Delivery status (2026-12-04): shipped off by default

**Documented in:** `Modules/Core/docs/rag/MODULE.md`, `Modules/CMS/docs/rag/MODULE.md`, `Modules/AI/docs/rag/MODULE.md`, `Modules/AI/docs/rag/ASSISTANT_DATA_TOOLS_USER.md`, `Modules/AI/docs/rag/ASSISTANT_EVALUATION.md`.

Tests: the plan's test files pass together (120 tests); AI Unit and Feature Assistance pass except 3 failures that exist identically at the plan base (AssistantBaselineGateTest, ScriptedAssistantRunnerTest; with DocumentationRead/SearchRouteTest, InAppApplicationContentAssistanceTest and TranslateMissingCommandTest they form the known set of this container, missing DB2 driver and stale vendor). Type coverage 100.0%, measured with a phpunit.xml without the modules absent from the cloud container (CRM, ERP, MES, SAO, Shop).

Still to run: the live evaluation `php artisan test:ai:evaluate-assistant --dataset=Modules/AI/docs/rag/evaluations/assistant-analysis.json` (live model calls, not a CI gate).

Divergences from the plan:
- Task 4: `PerspectiveEvidence` carries a fourth field `degraded` (`analysis_unanchored` when the floor could not be applied); Task 6: `AnalysisAnswer` carries it too, and `metadata.analysis.degraded` is their union.
- Task 4, final review: without a rerank server the coverage round is skipped, because Core drops the entity variants and the round would repeat the first query; `rounds` stays 1.
- Task 6: variant support is checked through the provider registry (`providerFor($source) instanceof ProvidesVariantRetrieval`); no Core method was added.
- Task 7: the evaluation case gains `expect_analysis_unavailable` and the assertion `analysis_unavailable_reason` to express the third dataset case.
- Final review: each hit is screened with the content tool's `validateContext` before it is numbered, unsafe hits are dropped; a guardrail failure on the analysis answer falls back to a normal answer with the new reason `unsafe_output`; the writer limit is the lower of 8000 and `ai.features.guardrails.in_app_max_output_length`; markers are renumbered to citation order so `[k]` is `citations[k-1]`, markers beyond the 10-citation cap are removed; grouped markers such as `[1, 2]` are split; the comparison has its own empty sentence `ai.analysis.no_comparison`; the stream relays `analysis_unavailable` as a state delta; `timeout` bounds each of the two model calls.
- Code review (2026-12-08): the writer receives sentences with their sources as structured data instead of `[n]` markers in free text; it places the markers itself, turns bracketed numbers written in the text into round brackets, shortens by whole sentences without dropping the first sentence a text relies on, and shares the 10 citations across the texts so the cap never empties one. Section keys match by slug. The planner receives the recent turns when memory is on and returns the question rewritten to stand alone, used by the floor and the writer; the source is retried on earlier person turns when a follow-up names none. Coverage entities are skipped only when a query names them as a whole word. `ChatController` sends the mode through one `respond()` call.
- Not built: analysis turns are not recorded by `RagQueryRecorder` and the planner and writer token usage is not recorded; `selectSource()` ignores the page module context (one source today); embedding-based first selection of configured perspectives (left out by the plan).

## Global Constraints

- Analysis is server-side and starts only from an explicit analysis mode of the chat request; automatic routing is a later phase (decision 4).
- Perspectives are optional and per content type; no seeded list. Configured: the model picks the relevant ones and may add at most one, marked as proposed. None configured: the model proposes up to four, marked as proposed. A coverage summary is always returned (decision 5).
- Anchoring in the analysis: a hit must pass a high threshold against the perspective query that found it and a lower floor against the original request; both thresholds are settings (P6, owner decision 2026-11-27).
- A perspective with fewer than `min_per_perspective` contents gets one more round, with queries from the entities of the contents already found (P6).
- The answer: a summary per perspective citing only retrieved contents, a comparison, then the coverage summary (contents per perspective, proposed perspectives marked) (P6).
- One analysis counts as one `deep` request for `SearchCostGuard` (P6).
- A cap per perspective instead of the global cap of 50; extended contents excluded (P6, P0).
- Own switch `features.analysis.enabled` (false), independent of `search.variants.enabled` (spec section 11, call 5).
- Core stays AI-agnostic; CMS never depends on AI; the AI pipeline knows no perspective by name (decisions 12, P6).
- Every content shown or cited passes the same authorization as today's content tool (permission and ACL of the source).
- Tests in the owning module's `tests/`; classes for tests in `tests/Stubs/`. Type coverage stays 100. Pint from the laraplate root on explicit files.

## Review Focus

1. The planner answers with a perspective that has no query, an empty list, or a malformed answer: the turn falls back to a normal answer with `metadata.analysis_unavailable = 'planner_failed'`, never a refusal (Task 6).
2. The writer cites `[7]` when only 5 contents exist, or cites nothing: invalid markers are removed and a section without any valid citation says it found no content, never an invented source (Task 5).
3. A content the person may not read is returned by the engine for one perspective query: it never reaches the evidence, the prompt or the citations (Tasks 1 and 2).
4. The rate limit of deep searches is reached: the question is answered normally with `analysis_unavailable = 'rate_limited'` (Task 6).
5. With no rerank server: perspectives run with their first query only and without the floor, and the coverage summary still appears (Task 4).

---

### Task 1: Optional analysis contracts on application content providers (Core)

**Files:**
- Create: `Modules/Core/app/ApplicationContent/Contracts/ProvidesVariantRetrieval.php`
- Create: `Modules/Core/app/ApplicationContent/Contracts/ProvidesEvidenceEntities.php`
- Create: `Modules/Core/app/ApplicationContent/Contracts/ProvidesAnalysisPerspectives.php`
- Create: `Modules/Core/app/ApplicationContent/Data/AnalysisPerspective.php`
- Create: `Modules/Core/app/ApplicationContent/Data/EvidenceEntity.php`
- Modify: `Modules/Core/app/ApplicationContent/ApplicationContentRetrievalService.php`
- Modify: `Modules/Core/docs/rag/MODULE.md` (the application content provider section)
- Test: `Modules/Core/tests/Feature/ApplicationContent/ApplicationContentAnalysisContractsTest.php`, stubs in `Modules/Core/tests/Stubs/ApplicationContent/`

**Interfaces:**
- Produces:
  - `interface ProvidesVariantRetrieval { public function retrieveWithVariants(ApplicationContentQuery $query, array $variants, VariantFusionOptions $options, ApplicationContentAuthorization $authorization): ApplicationContentResult; }` (`$variants`: `list<QueryVariant>`).
  - `interface ProvidesEvidenceEntities { public function evidenceEntities(array $recordKeys, string $locale, ApplicationContentAuthorization $authorization): array; }` (`list<int|string>` in, `list<EvidenceEntity>` out).
  - `interface ProvidesAnalysisPerspectives { public function analysisPerspectives(): array; }` (`list<AnalysisPerspective>`).
  - `final readonly class AnalysisPerspective { __construct(public string $key, public string $label, public string $description) }` (key normalized like a slug; empty key or label rejected with `InvalidArgumentException`).
  - `final readonly class EvidenceEntity { __construct(public string $name, public string $type, public int $count) }` (`type` one of `people`, `locations`, `organizations`, `events`; `count` = contents carrying it).
  - `ApplicationContentRetrievalService::retrieveWithVariants(Request $request, ApplicationContentQuery $query, array $variants, VariantFusionOptions $options): ApplicationContentResult`, `::evidenceEntities(Request $request, string $source, array $recordKeys, string $locale): array`, `::analysisPerspectives(string $source): array`. The first two run the same identity, descriptor, permission and ACL steps as `retrieve()` and the same result invariants; a provider without the contract makes them throw `ApplicationContentUnavailableException` (`retrieveWithVariants`, `evidenceEntities`) or return `[]` (`analysisPerspectives`).

- [x] **Step 1: Write the failing tests** with stub providers: `retrieveWithVariants` passes the variants, options and the resolved authorization to the provider and enforces the invariants (a hit over `limit` throws); a provider without the contract throws `ApplicationContentUnavailableException`; a guest request throws as `retrieve()` does; `evidenceEntities` passes the authorization; `analysisPerspectives` returns `[]` for a provider without the contract; `AnalysisPerspective` normalizes `' Economia Globale '` to key `economia-globale` and rejects an empty label.
- [x] **Step 2: Run and see them fail:** `php artisan test --compact Modules/Core/tests/Feature/ApplicationContent/ApplicationContentAnalysisContractsTest.php`.
- [x] **Step 3: Implement**, sharing the authorization steps of `retrieve()` through a private method instead of copying them.
- [x] **Step 4: Run** the new file and `Modules/Core/tests/Feature/ApplicationContent`. Expected: PASS.
- [x] **Step 5: Document** the three optional contracts in the Core doc beside `ProvidesPermissionModel`.
- [x] **Step 6: Pint and commit** in `Modules/Core`: `feat(application-content): add optional analysis contracts for providers`.

### Task 2: The CMS provider implements the analysis contracts (CMS)

**Files:**
- Modify: `Modules/CMS/app/ApplicationContent/CmsApplicationContentRetrievalProvider.php`
- Modify: `Modules/CMS/database/seeders/CMSDatabaseSeeder.php` (`runtimeSettingDefinitions()`)
- Modify: `Modules/CMS/docs/rag/MODULE.md`
- Test: `Modules/CMS/tests/Feature/ApplicationContent/CmsApplicationContentAnalysisTest.php`

**Interfaces:**
- Consumes: Task 1 contracts and DTOs; `AdvancedSearchService::search(..., ?array $variants, ?VariantFusionOptions $variantOptions)`; `Content::tagsAcrossLocales()`; `Tag::$type`.
- Produces:
  - `retrieveWithVariants()`: the same as `retrieve()` (authorization, rehydration, projection, lexical fallback, truncation), but the search call passes `variants: $variants, variantOptions: $options` and `perPage: min(50, $query->limit + 1)` as today.
  - `evidenceEntities()`: for the record keys the authorized query can read, the tags of type `people`, `locations`, `organizations`, `events` with their name in `$locale` (explicit translation, else the default locale), grouped by `(type, name)` with `count`, sorted by count descending then name, at most 20.
  - `analysisPerspectives()`: reads `config('cms.analysis.perspectives')`, a map of `Entity` name to `list<array{key: string, label: string, description: string}>`, keeps the entries of entities of type contents, skips malformed entries, dedupes by key (first wins) and returns `list<AnalysisPerspective>`.
  - Seeded setting: `analysis.perspectives`, type `Json`, value `[]` (empty map), group `cms`, description "Analysis perspectives per content type: entity name to a list of {key, label, description}; empty means the assistant proposes them".

- [x] **Step 1: Write the failing tests:** `retrieveWithVariants` forwards the variants to the search (Mockery of `AdvancedSearchService` asserting the arguments) and drops a content the ACL hides; `evidenceEntities` returns `people` and `events` tags with counts, ignores `topics` and `search` tags, uses the requested locale name, and leaves out contents the person may not read; `analysisPerspectives` with `cms.analysis.perspectives = ['post' => [['key' => 'politica', 'label' => 'Politica', 'description' => '...'], ['key' => 'bad']], 'category' => [['key' => 'x', 'label' => 'X', 'description' => '']]]` returns only `politica` (malformed entry skipped, `category` is not a content type); empty setting returns `[]`.
- [x] **Step 2: Run and see them fail:** `php artisan test --compact Modules/CMS/tests/Feature/ApplicationContent/CmsApplicationContentAnalysisTest.php`.
- [x] **Step 3: Implement** the three methods and the setting.
- [x] **Step 4: Run** the new file and `Modules/CMS/tests/Feature/ApplicationContent`. Expected: PASS.
- [x] **Step 5: Document** in `MODULE.md`: the setting, its shape with an example, empty by default, and that the provider supports the analysis.
- [x] **Step 6: Pint and commit** in `Modules/CMS`: `feat(application-content): let the CMS provider serve the assistant analysis`.

### Task 3: The analysis planner (AI)

**Files:**
- Modify: `Modules/AI/app/Enums/AiModelFeature.php` (case `Analysis = 'analysis'`, setting `features.analysis.model`, description, default choice like `SearchOrchestration`)
- Modify: `Modules/AI/database/seeders/AIDatabaseSeeder.php` (`runtimeSettingDefinitions()`: the analysis settings below)
- Modify: `Modules/AI/config/config.php` (`features.analysis` defaults)
- Create: `Modules/AI/app/Data/Analysis/AnalysisPlanData.php`, `Modules/AI/app/Data/Analysis/PlannedPerspectiveData.php`
- Create: `Modules/AI/app/Services/Assistance/Analysis/AnalysisPlan.php`, `Modules/AI/app/Services/Assistance/Analysis/PlannedPerspective.php`
- Create: `Modules/AI/app/Services/Assistance/Analysis/AnalysisPlanner.php`
- Test: `Modules/AI/tests/Integration/Analysis/AnalysisPlannerTest.php`, `Modules/AI/tests/Integration/AiModelFeatureWiringTest.php` (existing)

**Interfaces:**
- Consumes: `AnalysisPerspective` (Task 1); `ChatAgent::forFeature(AiModelFeature::Analysis, $prompt)->withTimeout(...)->withTemperature(0.0)->structured(...)` as in `LlmSearchService`.
- Produces:
  - Settings (group `ai`, config `ai.features.analysis.*`): `enabled` false (Boolean), `queries_per_perspective` 3 (Integer), `proposed_max` 4 (Integer), `results_per_perspective` 8 (Integer), `min_per_perspective` 3 (Integer), `perspective_anchor` 0.5 (Float), `request_floor` 0.2 (Float), `timeout` 20.0 (Float).
  - `final readonly class PlannedPerspective { __construct(public string $key, public string $label, public bool $proposed, public array $queries) }` (`list<string>`, 1 to `queries_per_perspective`).
  - `final readonly class AnalysisPlan { __construct(public array $perspectives) }` (`list<PlannedPerspective>`, at least one).
  - `final readonly class AnalysisPlanner { public function plan(string $question, string $locale, array $configured): ?AnalysisPlan }` (`$configured`: `list<AnalysisPerspective>`). Constructor takes `?Closure $chatAgentFactory = null` like `LlmSearchService`.
  - Rules the planner enforces after the model answers: with configured perspectives, keep only configured keys (their label from configuration, `proposed` false) plus at most one entry not configured (`proposed` true); with none configured, keep at most `proposed_max`, all `proposed` true; drop perspectives with no non-empty query; trim and cap queries; `null` when nothing is left or the call fails (no exception).
  - System prompt: given the question, its language and the configured perspectives (key, label, description) or none, choose the relevant perspectives, write short keyword queries in the language of the question for each, naming the people, places, organizations and events relevant to that perspective; at most one perspective outside the configured list.

- [x] **Step 1: Write the failing tests** with a scripted agent (the `chatAgentFactory` seam): configured `[politica, economia]` and an answer with `politica`, `economia`, `militare`, `societa` keeps three (`militare` proposed, `societa` dropped); no configured and an answer with five keeps four, all proposed; a perspective with no query is dropped; a failing agent returns `null`; the wiring test covers the new feature case.
- [x] **Step 2: Run and see them fail:** `php artisan test --compact Modules/AI/tests/Integration/Analysis/AnalysisPlannerTest.php`.
- [x] **Step 3: Implement.**
- [x] **Step 4: Run** the new file and `Modules/AI/tests/Integration/AiModelFeatureWiringTest.php`. Expected: PASS.
- [x] **Step 5: Pint and commit** in `Modules/AI`: `feat(assistant): plan an analysis by perspectives`.

### Task 4: Retrieval per perspective with the floor and the coverage round (AI)

**Files:**
- Create: `Modules/AI/app/Services/Assistance/Analysis/PerspectiveEvidence.php`
- Create: `Modules/AI/app/Services/Assistance/Analysis/PerspectiveRetriever.php`
- Test: `Modules/AI/tests/Integration/Analysis/PerspectiveRetrieverTest.php`, stubs in `Modules/AI/tests/Stubs/`

**Interfaces:**
- Consumes: `AnalysisPlan`/`PlannedPerspective` (Task 3); `ApplicationContentRetrievalService::retrieveWithVariants()`, `::evidenceEntities()` (Task 1); `QueryVariant`, `VariantFusionOptions` (Core); `IReranker` resolved to `CrossEncoderService`; `ApplicationContentHit`.
- Produces:
  - `final readonly class PerspectiveEvidence { __construct(public PlannedPerspective $perspective, public array $hits, public int $rounds) }` (`list<ApplicationContentHit>`).
  - `final readonly class PerspectiveRetriever { public function retrieve(Request $request, string $source, string $question, string $locale, AnalysisPlan $plan): array }` returning `list<PerspectiveEvidence>` in plan order.
  - Per perspective: one `retrieveWithVariants()` with query = the first query, variants = the other queries (source `perspective:<key>`), options = `VariantFusionOptions` with `enabled` true, `maxVariants` = `queries_per_perspective - 1`, `anchorThreshold` = `perspective_anchor`, the other values from `VariantFusionOptions::fromConfig()`, and `limit` = `results_per_perspective`.
  - Floor: the hits are scored against the person's question with the reranker on `label + ' ' + excerpt`; hits under `request_floor` are dropped. If the reranker fails or is not configured, no floor is applied and the degradation `analysis_unanchored` is recorded on the result.
  - Coverage round: for a perspective with fewer than `min_per_perspective` hits after the floor, `evidenceEntities()` over the record keys of all hits found so far; the three most frequent entity names not already in the perspective's queries become extra variants of one more `retrieveWithVariants()` for that perspective; new hits are merged after the first ones, deduped by `id`, still capped at `results_per_perspective`; `rounds` is 2. At most one extra round.
  - A `retrieveWithVariants()` that throws leaves that perspective empty, never the whole analysis.

- [x] **Step 1: Write the failing tests** with a fake retrieval service and a fake reranker: options carry `perspective_anchor` and the variants carry source `perspective:economia`; hits under the floor are dropped; a reranker that throws keeps all hits and records `analysis_unanchored`; a perspective with 1 hit triggers the coverage round with the top entities as variants and `rounds` 2; a perspective with enough hits does not; a failing perspective leaves the others intact.
- [x] **Step 2: Run and see them fail:** `php artisan test --compact Modules/AI/tests/Integration/Analysis/PerspectiveRetrieverTest.php`.
- [x] **Step 3: Implement.**
- [x] **Step 4: Run again.** Expected: PASS.
- [x] **Step 5: Pint and commit** in `Modules/AI`: `feat(assistant): retrieve the contents of each perspective`.

### Task 5: The analysis writer and the answer (AI)

**Files:**
- Create: `Modules/AI/app/Data/Analysis/AnalysisAnswerData.php`, `Modules/AI/app/Data/Analysis/AnalysisSectionData.php`
- Create: `Modules/AI/app/Services/Assistance/Analysis/AnalysisWriter.php`
- Create: `Modules/AI/app/Services/Assistance/Analysis/AnalysisAnswer.php`
- Modify: `Modules/AI/lang/{de,en,es,it,sl}/ai.php` (keys `ai.analysis.comparison`, `ai.analysis.coverage`, `ai.analysis.proposed`, `ai.analysis.contents`, `ai.analysis.no_content`; every language, the parity test requires it)
- Test: `Modules/AI/tests/Integration/Analysis/AnalysisWriterTest.php`

**Interfaces:**
- Consumes: `PerspectiveEvidence` (Task 4); `ChatAgent::forFeature(AiModelFeature::Analysis, ...)` structured output.
- Produces:
  - `final readonly class AnalysisAnswer { __construct(public string $text, public array $citations, public array $coverage) }`: `citations` = `list<array{kind: 'content', label: string, reference: string, excerpt: string}>` (at most 10, in order of first use); `coverage` = `list<array{key: string, label: string, proposed: bool, contents: int, rounds: int, references: list<array{label: string, reference: string}>}>`.
  - `final readonly class AnalysisWriter { public function write(string $question, string $locale, array $evidence): ?AnalysisAnswer }` (`list<PerspectiveEvidence>`); constructor `?Closure $chatAgentFactory = null`.
  - The evidence is numbered `[1]..[N]` across perspectives (a content in two perspectives keeps one number), passed to the model as untrusted data with label and excerpt only. The model returns one section per perspective key and a comparison, each with `[n]` markers.
  - After the model: markers outside `1..N` are removed; a section with no valid marker becomes the localized `analysis.no_content` sentence; a missing perspective gets that sentence too.
  - Text layout, in the question locale: for each perspective `## <label>` (with ` (<analysis.proposed>)` when proposed), its section; then `## <analysis.comparison>` and the comparison; then `## <analysis.coverage>` with one line per perspective `- <label>: <n> <analysis.contents>`. The text is cut to fit 8000 characters by shortening sections, never the coverage.
  - `null` when the model fails.

- [x] **Step 1: Write the failing tests** with a scripted agent: markers `[1]` and `[7]` with 5 contents keep `[1]` and drop `[7]`; a section without markers becomes the no-content sentence; a proposed perspective shows the marker; the coverage lists every perspective with its count even when its section is empty; citations hold the cited contents only, at most 10, in first-use order; a 12000-character answer is cut under 8000 with the coverage intact; a failing agent returns `null`.
- [x] **Step 2: Run and see them fail:** `php artisan test --compact Modules/AI/tests/Integration/Analysis/AnalysisWriterTest.php`.
- [x] **Step 3: Implement.**
- [x] **Step 4: Run again.** Expected: PASS.
- [x] **Step 5: Pint and commit** in `Modules/AI`: `feat(assistant): write the analysis answer with sections and coverage`.

### Task 6: Analysis mode on the chat request (AI)

**Files:**
- Create: `Modules/AI/app/Enums/AssistantMode.php` (`Chat = 'chat'`, `Analysis = 'analysis'`)
- Create: `Modules/AI/app/Services/Assistance/Analysis/PerspectiveAnalysisService.php`
- Modify: `Modules/AI/app/Http/Requests/SendMessageRequest.php` (`'mode' => ['nullable', 'in:chat,analysis']`)
- Modify: `Modules/AI/app/Http/Controllers/ChatController.php`, `Modules/AI/app/Http/Controllers/AgentController.php`, `Modules/AI/app/Services/AssistAgentService.php` (forward the mode; relay `metadata.analysis` as a `stateDelta(['analysis' => ...])`)
- Modify: `Modules/AI/app/Services/Assistance/Contracts/InAppAssistanceServiceInterface.php`, `Modules/AI/app/Services/Assistance/InAppAssistanceService.php` (`respond()` gains a trailing `AssistantMode $mode = AssistantMode::Chat`), and every caller (`LiveAssistantRunner`, test runners)
- Modify: `Modules/AI/app/Services/ApplicationContent/ApplicationContentToolProvider.php` (extract the authorized-descriptor plus router choice into `public function selectSource(AssistantAccessContext $context, string $userQuery): ?string`)
- Test: `Modules/AI/tests/Feature/Assistance/PerspectiveAnalysisModeTest.php`, `Modules/AI/tests/Integration/Analysis/PerspectiveAnalysisServiceTest.php`

**Interfaces:**
- Consumes: Tasks 3 to 5; `ApplicationContentRetrievalService::analysisPerspectives()`; `SearchCostGuard::allowsDeep(string $person)`.
- Produces:
  - `final readonly class PerspectiveAnalysisService { public function analyze(Request $request, AssistantAccessContext $access, string $question): AnalysisAnswer|string }` returning the answer, or a reason string: `disabled`, `rate_limited`, `source_unavailable`, `planner_failed`, `no_evidence`, `writer_failed`.
  - Order: `features.analysis.enabled` (else `disabled`); `SearchCostGuard::allowsDeep('user:' . $user->getAuthIdentifier())` once (else `rate_limited`); `selectSource()` plus a provider supporting variant retrieval (else `source_unavailable`); planner (else `planner_failed`); retriever; no hit in any perspective → `no_evidence`; writer (else `writer_failed`).
  - In `respond()`, with `AssistantMode::Analysis`: input guardrails and turn bookkeeping as today, then `analyze()`. An `AnalysisAnswer` goes through `guardrails->validateOutput()` and is stored with `metadata = ['citations' => ..., 'analysis' => ['perspectives' => <coverage>, 'degraded' => list<string>]]`; a reason string continues with the normal chat path and adds `metadata.analysis_unavailable = <reason>`. `AssistantMode::Chat` is exactly today's path.

- [x] **Step 1: Write the failing tests:** service-level with fakes for planner, retriever, writer, cost guard and source selection (each reason string in order; the happy path returns the answer; the cost guard is asked once per analysis); feature-level through `POST /app/crud/insert/ai/conversations/{conversation}/messages` with `mode=analysis` and the setting on, the AI seams faked: the stored assistant message has `metadata.analysis.perspectives` and content with `## ` sections; with the setting off the turn answers normally with `analysis_unavailable = 'disabled'`; `mode=other` is rejected with 422; a request without `mode` behaves as before (existing ChatController tests unchanged).
- [x] **Step 2: Run and see them fail.**
- [x] **Step 3: Implement.**
- [x] **Step 4: Run** the new files, `Modules/AI/tests/Feature` and `Modules/AI/tests/Integration`. Expected: PASS.
- [x] **Step 5: Pint and commit** in `Modules/AI`: `feat(assistant): answer by perspectives in analysis mode`.

### Task 7: Evaluation and documentation (AI)

**Files:**
- Modify: `Modules/AI/app/Services/Assistance/Evaluation/AssistantEvaluationCase.php`, `AssistantEvaluationDataset.php` (optional case key `mode`, surface `analysis`)
- Modify: `Modules/AI/app/Services/Assistance/Evaluation/Live/LiveAssistantRunner.php` (pass the case mode), `Live/LiveAssistantEvaluator.php` (assertion `analysis_coverage`: for `analysis` cases, `metadata.analysis.perspectives` is non-empty and every perspective has a `contents` count; for other cases it is not asserted)
- Create: `Modules/AI/docs/rag/evaluations/assistant-analysis.json` (synthetic dataset, 3 cases: configured perspectives, none configured, a question with no matching content expecting `analysis_unavailable`)
- Modify: `Modules/AI/docs/rag/ASSISTANT_EVALUATION.md`, `Modules/AI/docs/rag/MODULE.md`, `Modules/AI/docs/rag/ASSISTANT_SCOPE.md` or the assistant user doc that lists the assistant's capabilities
- Test: the existing evaluation dataset and evaluator tests in `Modules/AI/tests/`

**Interfaces:**
- Consumes: `AssistantMode` (Task 6).

- [x] **Step 1: Write the failing tests:** the dataset reader accepts `mode` and surface `analysis` and rejects `mode` with another surface; the scripted runner passes the mode; `analysis_coverage` passes on a run with perspectives and fails on one without.
- [x] **Step 2: Run and see them fail.**
- [x] **Step 3: Implement** and write the dataset.
- [x] **Step 4: Run** `Modules/AI/tests/Integration` and `Modules/AI/tests/Unit` evaluation tests. Expected: PASS.
- [x] **Step 5: Document:** the analysis mode for users (what it does, that it is off by default, the coverage summary, that it counts as a deep search), for operators (the settings, `cms.analysis.perspectives`, the rerank server for anchoring) and for developers (the pipeline, the contracts, the metadata, the evaluation command with the new dataset).
- [x] **Step 6: Pint and commit** in `Modules/AI`: `feat(assistant): evaluate and document the perspective analysis`.

### Task 8: Close the plan

**Files:**
- Modify: this plan (laraplate)

- [x] **Step 1:** Run every test file named in this plan in one call and the type coverage, and record the results.
- [x] **Step 2:** Write `## Delivery status (date): ...` with divergences, the live evaluation still to run (`test:ai:evaluate-assistant --dataset=Modules/AI/docs/rag/evaluations/assistant-analysis.json`, live model calls), and `**Documented in:**` naming the docs of Tasks 1, 2 and 7; set `status: completed`.
- [x] **Step 3:** Commit the plan in laraplate with the submodule pointers of `Modules/Core`, `Modules/CMS` and `Modules/AI` moved to their new commits.
