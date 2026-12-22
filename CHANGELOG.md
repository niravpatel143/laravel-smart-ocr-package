# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [4.2.3] - 2026-12-22

### Changed
- README: intro now covers the AI document agent, workflow engine and local agent training; new use case and three FAQ entries about them
- `composer.json`: description mentions the AI document agent; added keywords `ai-agent`, `document-agent`, `agentic`, `intelligent-document-processing`, `idp`, `document-automation`, `workflow-engine`, `machine-learning`, `human-in-the-loop`

## [4.2.2] - 2026-12-22

### Changed
- README: keyword-rich title and intro, new Use Cases and FAQ sections, absolute image URLs so images render on Packagist
- README: fixed badges that linked to the wrong repository; version and PHP badges now update automatically
- `composer.json`: search-focused description, expanded keywords, `homepage`, `support` and `funding` links
- `composer.json`: removed the hardcoded `version` field; versions now come from git tags

### Added
- `CONTRIBUTING.md`

## [4.2.0] - 2026-12-17

### Added

#### Workflow Orchestration Engine (`src/Workflow/`)
- `WorkflowBuilder` — fluent DSL to define document pipelines: `->input()->ocr()->classify()->condition()->agent()->output()->build()`
- `WorkflowDefinition` — validated, serializable pipeline definition with DFS cycle detection
- `WorkflowExecutor` — step-by-step runner: retries per node, `on_failure` routing, conditional branching, `needs_review` propagation
- `WorkflowContext` — dot-notation shared state bag (`ctx->get('ocr.text')`, `ctx->set('extracted.total', …)`), serializable for queue persistence
- `WorkflowResult` — final outcome with `isCompleted()`, `needsReview()`, `isFailed()`, `get(key)`, `nodeResult(id)`, `totalDurationMs`
- `WorkflowRegistry` — register named workflows, `SmartOCR::runWorkflow('name', $file)`
- `ProcessWorkflowJob` — `ShouldQueue` job, 3 retries, 30/60/120 s backoff
- `WorkflowExecution` model + migration — persists queue state (`pending → running → paused → completed → failed`)
- 14 built-in node types: `InputNode`, `OcrNode`, `ClassifierNode`, `ExtractNode`, `PatternMatcherNode`, `ValidationNode`, `DuplicateCheckNode`, `AgentNode`, `ConditionNode`, `HumanReviewNode`, `TransformNode`, `EventNode`, `CustomNode`, `OutputNode`
- `ConditionBuilder` sub-builder — `->when(callable, 'node')->otherwise('node')->end()`
- `AgentNodeBuilder` sub-builder — `->expect()->extract()->validate()->withTrainedAgent()->autoFlag()->end()`
- 4 events: `WorkflowStarted`, `WorkflowCompleted`, `WorkflowFailed`, `WorkflowNodeExecuted`
- 4 exceptions: `WorkflowException`, `WorkflowCycleException`, `WorkflowTimeoutException`, `NodeExecutionException`
- `SmartOCR::workflow(string $name): WorkflowBuilder` facade method
- `SmartOCR::runWorkflow(string $name, $file): WorkflowResult` facade method
- `config/smart-ocr.php` — `workflow.max_steps`, `workflow.timeout`, `workflow.queue.*` keys
- 45 new tests across 4 files: `WorkflowBuilderTest`, `WorkflowExecutorTest`, `WorkflowNodesTest`, `WorkflowIntegrationTest`

#### Training Critical Fixes
- `TrainedRulesEngine::extractWithConfidence()` — returns `['data', 'confidence']` where `confidence[field]` = matched pattern's `precision_score`
- `AgentExecutor` — propagates pattern `precision_score` into `fieldConfidence[field]['confidence']` (was always `null`)
- `TrainedAgent::rollbackToVersion(int $version)` — deactivates all current patterns, reactivates target version patterns, updates `agent.version`
- `AgentTrainer::rollback(int $version)` — fluent wrapper on model rollback
- `EvaluationReport::precision(string $field)`, `recall()`, `fpr()`, `fnr()` — per-field precision/recall/FPR/FNR accessors
- `EvaluationReport::toArray()` — now includes `precision`, `recall`, `fpr`, `fnr`, `tp`, `fp`, `fn`, `tn` per field
- `ExtractionEvaluator` — reworked inner loop to track explicit TP/FP/FN/TN counts per field
- 16 new tests in `CriticalFixesTest` covering confidence propagation, rollback, precision/recall, and multi-document-type training

#### README
- Feature highlights grid with 8 feature pillar badges at the top
- Workflow Engine section: ASCII architecture diagram, sequential, conditional, agent-node, and named-workflow examples; 14-node reference table
- Auto Document Agent section: "How It Works" ASCII pipeline diagram (5 steps → AgentResult)
- Architecture diagram images for Workflow Engine and Document Agent

### Changed
- `OCRManager::workflow(string $name): WorkflowBuilder` — new method
- `OCRManager::runWorkflow(string $name, $file, array $inputs = []): WorkflowResult` — new method
- `SmartOCRServiceProvider` — registers `WorkflowRegistry` as a singleton
- Version badge updated to `4.2.0`

---

## [4.1.0] - 2026-12-17

### Added

#### Review Queue
- `AgentReview` model — stores extracted data, OCR text, issues, suggested actions, and review status per document
- `AgentReview::createFromResult()` / `approve()` / `reject()` — workflow transitions with reviewer ID and notes
- `FlagAgentResultForReview` listener — auto-creates reviews for `needs_review`, `failed`, `partially_completed` results when `auto_flag = true`
- `AgentReviewFlagged` and `AgentReviewResolved` events
- `AgentReviewController` — REST API: `index`, `show`, `approve`, `reject`
- Review routes `GET|POST /smart-ocr/agent-reviews/*` with configurable auth middleware via `smart-ocr.agent.review.route_middleware`
- `ocr_text` column on `agent_reviews` — stores raw OCR text so approved reviews become training examples

#### Local Agent Training & Learning Engine
- `AgentTrainer` fluent builder: `create()` / `load()` → `forType()` → `field()` → `save()` → `addExample()` → `train()` → `evaluate()`
- `AgentTrainer::addExampleFromApprovedReview()` — convert approved human corrections into training data automatically
- `PatternLearner` — derives regex extraction patterns from labelled OCR examples; scores by precision; discards patterns below configurable threshold
- `ClassificationLearner` — term-frequency weights; terms in ≥ 50 % of training examples get weight 1.0–5.0
- `TrainedRulesEngine` — wraps `RulesEngine`, applies learned patterns; overrides baseline when pattern precision ≥ 0.80
- `TrainedClassifier` — wraps `DocumentClassifier`, boosts scores using learned term weights
- `TrainedDocumentProfile` — dynamic field schema built from `TrainedAgent.field_definitions`
- `ExtractionEvaluator` — per-field accuracy before and after training
- `ExtractionEvaluator::evaluateHoldout()` — honest evaluation on data **not** used during training
- `EvaluationReport` — `accuracy()`, `baselineAccuracy()`, `improvement()`, `improvedFields()`, `overallImprovement()`
- `DocumentAgent::withTrainedAgent(string|TrainedAgent)` — inject trained agent into the processing pipeline
- `AgentResult::$ocrText` — raw OCR text stored for training workflows
- `php artisan smart-ocr:train {agent} [--evaluate]` — train an agent and print evaluation report
- 6 database migrations: `agent_reviews`, `trained_agents`, `training_examples`, `learned_patterns`, `classification_weights`, `ocr_text` on `agent_reviews`
- `loadMigrationsFrom()` in `SmartOCRServiceProvider` — migrations run automatically without manual publishing

#### Tests (90 new, all passing)
- `PatternLearnerTest`, `ClassificationLearnerTest`, `AgentTrainerTest`, `ExtractionEvaluatorTest` — 36 unit tests
- `AgentReviewTest` — 15 review lifecycle tests
- `TrainingSystemAuditTest` — train/test split, unseen layouts, false-positive rates, data isolation, offline operation, cascade deletes (23 tests)
- `MigrationRollbackTest` — all 5 new tables roll back cleanly (10 tests)
- `AgentReviewSecurityTest` — auth gap documented, job retry config, no secrets in job payload (8 tests)

### Changed
- `SmartOCRServiceProvider` — `loadMigrationsFrom()` added; no need to publish migrations manually
- `config/smart-ocr.php` — `agent.review.route_middleware` key added (default `[]`)
- Review routes apply `route_middleware` dynamically from config

### Fixed
- `ExtractionEvaluator::evaluate()` docblock warns about data leakage when called without explicit examples; use `evaluateHoldout()` for unbiased measurement

### Security
- Review API is unauthenticated by default — set `agent.review.route_middleware => ['auth:sanctum']` to protect document PII
- `ProcessAgentJob` verified to not serialize API keys into queue payload

---

## [4.0.0] - 2026-12-10

### Added
- Auto Document Agent — `SmartOCR::agent($file)` fluent pipeline
- `DocumentAgent` with `extract()`, `validate()`, `checkDuplicates()`, `expect()`, `using()`, `prefer()`, `schema()`, `run()` steps
- `AgentResult` — immutable result: `status`, `data`, `issues`, `suggestedActions`, `executionReport`, `confidence`
- `AgentExecutor` — step-based engine: classify → extract_fields → validate_fields → check_duplicates
- `DocumentClassifier` — keyword-based document type scoring
- `RulesEngine` — regex/heuristic field extraction with type casting (string, currency, number, date, boolean)
- `DocumentProfile` / `DocumentProfileRegistry` — pluggable field schemas per document type
- `ProcessAgentJob` — queue-ready job with 3 retries and exponential backoff (30 / 60 / 120 s)
- `DocumentAgentCompleted`, `DocumentAgentFailed`, `DocumentAgentNeedsReview`, `DocumentAgentStarted` events
- Built-in profiles: invoice, receipt, contract, bank_statement, purchase_order, tax_form, medical_record, insurance_claim, payslip, delivery_note

---

## [3.0.0] - 2026-09-25

### Added
- `SmartOCR::from()` fluent API with `DocumentSource` (path, UploadedFile, disk path, bytes)
- Schema extraction: `#[Field]`, `#[ListOf]` attributes, `SchemaBuilder`, `RulesEngine` (free), `LlmEngine`
- `ExtractionResult` with `field()`, `needsReview()`, `isConfident()`, `sendToReview()`
- `FieldResult` with per-field confidence (never invented) and `FieldCitation` (page + bbox)
- `OcrResult::toMarkdown()` and `OcrResult::chunks()` for RAG pipelines
- `OcrResult::redact()` — PII redaction (email, phone, card, IBAN, custom regex)
- `OcrResult::classify()` — rule-based document classification
- `OcrResult::cost()` — cost estimate DTO
- `SmartOCR::from()->cheapest()`, `->best()`, `->escalateTo()`, `->cache()` smart routing
- `MistralOcrDriver` — Mistral OCR API (`mistral-ocr-latest`)
- `OpenAiCompatibleDriver` — generic driver for Ollama, LM Studio, or any OpenAI-compatible endpoint
- `OcrReview` model + migration for human review queue
- `ReviewRequested` and `ReviewCompleted` events
- `HasOcrDocuments` Eloquent trait
- `ExtractionNeedsReview` event
- `smart-ocr:eval` command — per-driver accuracy, confidence, cost report
- `BudgetExceededException` — thrown when cost estimate exceeds `routing.max_cost_per_document`
- `OcrRouter` — driver selection by cost or quality order
- Pricing config (`smart-ocr.pricing.*`) — all prices configurable, never hardcoded

### Changed
- `SmartOCR::fake()` now supports `sequence()`, `assertReadWith()`, `assertUsedDriver()`, `preventStrayRequests()`
- `OcrDriverBuilder::async()` triggers `E_USER_DEPRECATED` (was silent no-op)
- MIME type detection now uses `finfo` instead of file extension (fixes UploadedFile handling)
- `TesseractDriver` no longer deletes files it didn't create
- Hardcoded confidence values (`0.95`, `1.0`, `0.0`) removed — all confidence is now real or `null`
- Retry logic limited to HTTP 429, 5xx, and network errors (was retrying 4xx)

### Deprecated
- `OcrDriverBuilder::async()` — remove from your code
- `DocumentParser::parse()` option `ai_cleanup` → use `use_ai_cleanup`
- `DocumentParser::parse()` option `detect_template` → use `auto_detect_template`

## [2.1.0] - 2026-09-23

### Added
- `OcrResult` unified value object returned by all drivers
- Google Cloud Vision, AWS Textract, Azure Computer Vision (Read 3.2 GA) drivers
- `SmartOCR::fake()` testing helper with `assertRead()` / `assertNothingRead()`
- `OcrFallbackUsed` event with metadata (requested driver, actual driver, reason)
- `smart-ocr:doctor` artisan health-check command
- `BoundingBoxNormalizer` — consistent box format across all drivers
- `Retryable` trait — exponential backoff with `RateLimitException` support
- `schema_version => 1` in `OcrResult::toArray()`

### Changed
- `OcrResult::confidence()` returns `null` for tesseract, claude, openai, pdf (these providers do not expose a real confidence score)
- AWS Textract sync/async decision now checks page count AND file size (multi-page PDFs always use async)
- Google API key sent via `x-goog-api-key` header instead of query string
- Azure driver uses Read 3.2 GA endpoint (was Image Analysis 4.0 preview)
- `ProcessOcrJob` no longer retries on `AuthenticationException`, `ConfigurationException`, or `UnsupportedDocumentException`
- `async()` on `OcrDriverBuilder` is deprecated (was always a no-op)

### Removed
- `composer.lock` (libraries should not commit lock files)
- `minimum-stability` and `prefer-stable` from `composer.json` (root-only settings)
- Dev/test artefacts (`package-evaluation.md`, `advanced-invoice-extractor.php`, temp files)

## [2.0.1] - 2026-09-25

### Fixed
- `OcrResult::confidence()` now returns `null` for providers that do not expose a genuine
  confidence score (Tesseract, Claude, OpenAI, PDF). Previously returned a static `0.95`.

### Changed
- README provider comparison table corrected.

## [2.0.0] - 2026-09-23

### Added
- `GoogleVisionDriver` — Google Cloud Vision API (images + PDFs up to 5 pages).
- `AwsTextractDriver` — AWS Textract with sync/async, table and form-field extraction.
- `AzureVisionDriver` — Azure Computer Vision Read API.
- `OcrResult` value object — unified result across all drivers.
- `OcrDriverBuilder` — fluent API: `.language()`, `.fallback()`, `.read()`.
- `BoundingBoxNormalizer` — normalized bounding boxes across all providers.
- `Retryable` trait — exponential back-off for cloud drivers.
- `ProcessOcrJob` + `OcrCompleted` / `OcrFailed` events.
- Six new exception classes.

### Changed
- `OCRManager::driver()` now returns `OcrDriverBuilder` (backward-compatible via `__call`).

## [1.0.3] - 2026-09-13

### Added
- Laravel 13 support.

## [1.0.0] - 2025-08-14

### Added
- Initial release with Tesseract, Claude Vision, OpenAI Vision, and PDF text-extraction drivers.
