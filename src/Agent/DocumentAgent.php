<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent;

use Illuminate\Http\UploadedFile;
use LaravelSmartOCR\Agent\Duplicate\DuplicateDetector;
use LaravelSmartOCR\Events\DocumentAgentCompleted;
use LaravelSmartOCR\Events\DocumentAgentFailed;
use LaravelSmartOCR\Events\DocumentAgentNeedsReview;
use LaravelSmartOCR\Events\DocumentAgentStarted;
use LaravelSmartOCR\Events\DocumentClassified;
use LaravelSmartOCR\Events\DocumentExtractionCompleted;
use LaravelSmartOCR\Events\DocumentValidationCompleted;
use LaravelSmartOCR\Services\OCRManager;
use LaravelSmartOCR\Training\Models\TrainedAgent;

/**
 * Fluent builder for autonomous document processing.
 *
 * Usage:
 *   $result = SmartOCR::agent($file)
 *       ->expect('invoice')
 *       ->extract()
 *       ->validate()
 *       ->run();
 */
final class DocumentAgent
{
    private string        $filePath;
    private string        $expectedType    = 'unknown';
    private bool          $doExtract       = false;
    private bool          $doValidate      = false;
    private bool          $checkDuplicates = false;
    private bool          $autoFlag        = false;
    private ?TrainedAgent $trainedAgent    = null;
    private ?string       $forcedDriver    = null;
    private array    $preferredDrivers = [];
    private ?string  $schema           = null;
    private array    $validationRules  = [];
    /** @var callable|null */
    private $onSuccess = null;
    /** @var callable|null */
    private $onFailure = null;
    private DuplicateDetector $duplicateDetector;

    public function __construct(
        private readonly OCRManager $manager,
        mixed $file,
        private readonly array $config = [],
    ) {
        $this->filePath          = $this->resolveFilePath($file);
        $this->duplicateDetector = new DuplicateDetector();
    }

    // ── Fluent configuration ──────────────────────────────────────────────

    /** Hint the expected document type (invoice, receipt, contract, etc.). */
    public function expect(string $type): self
    {
        $clone               = clone $this;
        $clone->expectedType = $type;
        return $clone;
    }

    /** Enable the field extraction step. */
    public function extract(): self
    {
        $clone            = clone $this;
        $clone->doExtract = true;
        return $clone;
    }

    /**
     * Enable the validation step.
     * @param array<string, string> $rules Optional Laravel-style rules, e.g. ['total' => 'required|numeric']
     */
    public function validate(array $rules = []): self
    {
        $clone                  = clone $this;
        $clone->doValidate      = true;
        $clone->validationRules = $rules;
        return $clone;
    }

    /** Enable duplicate detection. Requires a lookup callback via withDuplicateLookup(). */
    public function checkDuplicates(): self
    {
        $clone                 = clone $this;
        $clone->checkDuplicates = true;
        return $clone;
    }

    /** Force a specific OCR driver. */
    public function using(string $driver): self
    {
        $clone               = clone $this;
        $clone->forcedDriver = $driver;
        return $clone;
    }

    /** Prefer drivers in given order; first available is used. */
    public function prefer(array $drivers): self
    {
        $clone                   = clone $this;
        $clone->preferredDrivers = $drivers;
        return $clone;
    }

    /** Use a custom PHP class as the extraction schema. */
    public function schema(string $schemaClass): self
    {
        $clone         = clone $this;
        $clone->schema = $schemaClass;
        return $clone;
    }

    /**
     * Register a callback for duplicate lookup.
     * The callback receives array $fingerprint and must return string|null (matched ID or null).
     */
    public function withDuplicateLookup(callable $callback): self
    {
        $clone                     = clone $this;
        $clone->duplicateDetector  = $this->duplicateDetector->withLookup($callback);
        return $clone;
    }

    /** Callback executed when processing completes successfully. */
    public function onSuccess(callable $callback): self
    {
        $clone            = clone $this;
        $clone->onSuccess = $callback;
        return $clone;
    }

    /** Callback executed when processing has validation issues or fails. */
    public function onFailure(callable $callback): self
    {
        $clone            = clone $this;
        $clone->onFailure = $callback;
        return $clone;
    }

    /**
     * Run the agent using a named trained agent configuration.
     * Loads the TrainedAgent from the database by name or slug.
     * Automatically sets the expected document type from the trained agent.
     */
    public function withTrainedAgent(string|TrainedAgent $agent): self
    {
        $clone = clone $this;
        $clone->trainedAgent = $agent instanceof TrainedAgent
            ? $agent
            : (TrainedAgent::findByName($agent) ?? throw new \InvalidArgumentException("No trained agent found: '{$agent}'"));

        // Auto-set the expected type from the trained agent's config
        if ($clone->expectedType === 'unknown' && $clone->trainedAgent->document_type !== 'unknown') {
            $clone->expectedType = $clone->trainedAgent->document_type;
        }

        return $clone;
    }

    /**
     * Automatically create an AgentReview record when the result needs review.
     * Writes to the agent_reviews table via AgentReview::tryCreate().
     */
    public function autoFlag(bool $flag = true): self
    {
        $clone           = clone $this;
        $clone->autoFlag = $flag;
        return $clone;
    }

    // ── Execution ─────────────────────────────────────────────────────────

    /**
     * Run the agent synchronously and return a structured result.
     */
    public function run(): AgentResult
    {
        event(new DocumentAgentStarted($this->filePath, $this->expectedType));

        try {
            $result = $this->execute();
        } catch (\Throwable $e) {
            event(new DocumentAgentFailed($this->filePath, $e));
            throw $e;
        }

        // Dispatch lifecycle events
        event(new DocumentClassified($result->documentType, $result->executionReport->toArray()['classification'] ? (float) ($result->confidence['_classification'] ?? 0.0) : 0.0));

        if (! empty($result->data)) {
            event(new DocumentExtractionCompleted($result->documentType, $result->data));
        }

        if ($this->doValidate) {
            event(new DocumentValidationCompleted(
                $result->documentType,
                $result->issues,
                ! $result->hasIssues(),
            ));
        }

        if ($result->needsReview()) {
            event(new DocumentAgentNeedsReview(
                $result->documentType,
                array_map(fn($i) => $i->message, $result->issues),
            ));
        }

        event(new DocumentAgentCompleted($result));

        // Persist to review queue when flagging is enabled
        $shouldFlag = $this->autoFlag
            || config('smart-ocr.agent.review.auto_flag', false);

        if ($shouldFlag && in_array($result->status, ['needs_review', 'failed', 'partially_completed'], true)) {
            \LaravelSmartOCR\Models\AgentReview::tryCreate($result, $this->filePath, ocrText: $result->ocrText);
        }

        // Developer callbacks (document content is passed as untrusted data — callbacks must handle safely)
        if ($result->isSuccessful() && $this->onSuccess !== null) {
            ($this->onSuccess)($result->data);
        }

        if ($result->hasIssues() && $this->onFailure !== null) {
            ($this->onFailure)($result->issues);
        }

        return $result;
    }

    /**
     * Dispatch the agent job to a queue and return a PendingDispatch.
     */
    public function queue(): \Illuminate\Foundation\Bus\PendingDispatch
    {
        return \LaravelSmartOCR\Jobs\ProcessAgentJob::dispatch(
            filePath:         $this->filePath,
            expectedType:     $this->expectedType,
            doExtract:        $this->doExtract,
            doValidate:       $this->doValidate,
            checkDuplicates:  $this->checkDuplicates,
            forcedDriver:     $this->forcedDriver,
            preferredDrivers: $this->preferredDrivers,
            schema:           $this->schema,
            validationRules:  $this->validationRules,
        );
    }

    // ── Internal ──────────────────────────────────────────────────────────

    private function execute(): AgentResult
    {
        $planner  = new AgentPlanner();
        $executor = new AgentExecutor($this->manager, $planner, $this->duplicateDetector);

        if ($this->trainedAgent !== null) {
            $executor->setTrainedAgent($this->trainedAgent);
        }

        $driversConfig = $this->config['drivers'] ?? [];
        $defaultDriver = $this->config['default'] ?? 'tesseract';

        $selectedDriver = $planner->selectDriver(
            filePath:         $this->filePath,
            forcedDriver:     $this->forcedDriver,
            preferredDrivers: $this->preferredDrivers,
            defaultDriver:    $defaultDriver,
            driversConfig:    $driversConfig,
        );

        $steps = $planner->plan(
            expectedType:    $this->expectedType,
            doExtract:       $this->doExtract,
            doValidate:      $this->doValidate,
            checkDuplicates: $this->checkDuplicates,
            schema:          $this->schema,
        );

        return $executor->execute(
            filePath:        $this->filePath,
            selectedDriver:  $selectedDriver,
            steps:           $steps,
            expectedType:    $this->expectedType,
            doExtract:       $this->doExtract,
            doValidate:      $this->doValidate,
            checkDuplicates: $this->checkDuplicates,
            schema:          $this->schema,
            validationRules: $this->validationRules,
            config:          $this->config,
        );
    }

    private function resolveFilePath(mixed $file): string
    {
        if ($file instanceof UploadedFile) {
            return $file->getPathname();
        }

        if ($file instanceof \SplFileInfo) {
            return $file->getPathname();
        }

        if (is_string($file)) {
            return $file;
        }

        throw new \InvalidArgumentException(
            'DocumentAgent expects a file path string, UploadedFile, or SplFileInfo. Got: ' . get_debug_type($file)
        );
    }
}
