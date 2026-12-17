<?php declare(strict_types=1);

namespace LaravelSmartOCR\Training;

use LaravelSmartOCR\Models\AgentReview;
use LaravelSmartOCR\Training\Evaluation\EvaluationReport;
use LaravelSmartOCR\Training\Evaluation\ExtractionEvaluator;
use LaravelSmartOCR\Training\Learning\ClassificationLearner;
use LaravelSmartOCR\Training\Learning\PatternLearner;
use LaravelSmartOCR\Training\Models\ClassificationWeight;
use LaravelSmartOCR\Training\Models\LearnedPattern;
use LaravelSmartOCR\Training\Models\TrainedAgent;
use LaravelSmartOCR\Training\Models\TrainingExample;

/**
 * Fluent builder and orchestrator for the Local Agent Training & Learning Engine.
 *
 * Usage — create a new agent and train it:
 *
 *   $trainer = AgentTrainer::create('my-invoice-agent')
 *       ->forType('invoice')
 *       ->instructions('Focus on US-format invoices with GST')
 *       ->field('invoice_number', aliases: ['inv #', 'invoice no', 'bill no'], required: true)
 *       ->field('gst_amount',     type: 'currency', description: 'GST / tax amount', required: true)
 *       ->field('total',          type: 'currency', required: true)
 *       ->save();
 *
 *   $trainer->addExample($ocrText, ['invoice_number' => 'INV-001', 'gst_amount' => 90, 'total' => 1090]);
 *   $trainer->train();
 *   $report = $trainer->evaluate();
 *
 *   // Wire into DocumentAgent
 *   SmartOCR::agent($file)->withTrainedAgent('my-invoice-agent')->run();
 *
 * Usage — load and update an existing agent:
 *
 *   $trainer = AgentTrainer::load('my-invoice-agent');
 *   $trainer->addExample($newText, $newGroundTruth);
 *   $trainer->train(); // increments version, re-learns all patterns
 */
final class AgentTrainer
{
    private ?TrainedAgent $model = null;

    // Pending configuration (before save())
    private string  $pendingType         = 'unknown';
    private string  $pendingInstructions = '';
    private array   $pendingFields       = [];
    private array   $pendingRules        = [];
    private array   $pendingKeywords     = [];
    private float   $patternThreshold    = 0.5;

    private function __construct(private readonly string $name) {}

    // ── Factory ───────────────────────────────────────────────────────────

    public static function create(string $name): static
    {
        return new static($name);
    }

    public static function load(string $name): static
    {
        $instance        = new static($name);
        $agent           = TrainedAgent::findByName($name)
            ?? throw new \RuntimeException("No trained agent found with name '{$name}'.");
        $instance->model = $agent;
        // Populate pending state from stored model so chained calls work
        $instance->pendingType         = $agent->document_type;
        $instance->pendingInstructions = $agent->instructions ?? '';
        $instance->pendingFields       = $agent->field_definitions ?? [];
        $instance->pendingRules        = $agent->validation_config['rules'] ?? [];
        $instance->pendingKeywords     = $agent->classification_config['extra_keywords'] ?? [];
        $instance->patternThreshold    = (float) ($agent->training_config['pattern_threshold'] ?? 0.5);
        return $instance;
    }

    // ── Configuration fluent API ─────────────────────────────────────────

    public function forType(string $documentType): static
    {
        $this->pendingType = $documentType;
        return $this;
    }

    public function instructions(string $text): static
    {
        $this->pendingInstructions = $text;
        return $this;
    }

    /**
     * Add a field definition to the agent's extraction schema.
     *
     * @param string   $name        Machine-readable field name (snake_case)
     * @param string   $type        'string' | 'currency' | 'number' | 'integer' | 'date' | 'boolean'
     * @param string   $description Human-readable description used by the rules engine
     * @param string[] $aliases     Additional labels that may appear before this field's value
     * @param bool     $required    Whether the field must be present in every document
     */
    public function field(
        string $name,
        string $type        = 'string',
        string $description = '',
        array  $aliases     = [],
        bool   $required    = false,
    ): static {
        // Replace existing field with the same name if present
        $this->pendingFields = array_values(array_filter(
            $this->pendingFields,
            fn($f) => ($f['name'] ?? '') !== $name,
        ));

        $this->pendingFields[] = [
            'name'        => $name,
            'type'        => $type,
            'description' => $description ?: $name,
            'aliases'     => $aliases,
            'required'    => $required,
        ];

        return $this;
    }

    /**
     * Add a Laravel-style validation rule for a field.
     * Example: ->validate('total', 'required|numeric|min:0.01')
     */
    public function validate(string $field, string $rules): static
    {
        $this->pendingRules[$field] = $rules;
        return $this;
    }

    /**
     * Add extra keywords that boost classification confidence for the agent's type.
     */
    public function classifyWith(array $keywords): static
    {
        $this->pendingKeywords = array_merge($this->pendingKeywords, $keywords);
        return $this;
    }

    /**
     * Set the minimum precision a learned pattern must achieve to be kept.
     * Lower values keep more patterns; higher values keep only the most reliable.
     */
    public function patternThreshold(float $threshold): static
    {
        $this->patternThreshold = max(0.0, min(1.0, $threshold));
        return $this;
    }

    // ── Persistence ───────────────────────────────────────────────────────

    /**
     * Persist the agent configuration.  Creates a new record or updates the
     * existing one.  Returns the same AgentTrainer so the chain continues.
     */
    public function save(): static
    {
        $data = [
            'name'                   => $this->name,
            'slug'                   => \Illuminate\Support\Str::slug($this->name),
            'document_type'          => $this->pendingType,
            'status'                 => $this->model?->status ?? 'draft',
            'version'                => $this->model?->version ?? 1,
            'instructions'           => $this->pendingInstructions ?: null,
            'field_definitions'      => $this->pendingFields ?: null,
            'validation_config'      => $this->pendingRules ? ['rules' => $this->pendingRules] : null,
            'classification_config'  => $this->pendingKeywords ? ['extra_keywords' => $this->pendingKeywords] : null,
            'training_config'        => ['pattern_threshold' => $this->patternThreshold],
        ];

        if ($this->model === null) {
            $this->model = TrainedAgent::create($data);
        } else {
            $this->model->update($data);
            $this->model->refresh();
        }

        return $this;
    }

    // ── Training examples ─────────────────────────────────────────────────

    /**
     * Add a labelled training example from raw OCR text.
     *
     * @param string               $ocrText     The extracted text of the document.
     * @param array<string, mixed> $groundTruth Mapping of field name → correct value.
     * @param string               $name        Optional human-readable label.
     */
    public function addExample(string $ocrText, array $groundTruth, string $name = ''): TrainingExample
    {
        $this->requireSaved();

        $hash    = hash('sha256', $ocrText);
        $example = $this->model->trainingExamples()->create([
            'name'         => $name ?: null,
            'document_hash'=> $hash,
            'ocr_text'     => $ocrText,
            'ground_truth' => $groundTruth,
            'source'       => 'manual',
        ]);

        $this->model->increment('example_count');

        return $example;
    }

    /**
     * Add a training example from an approved AgentReview.
     * The review's extracted_data becomes the ground truth.
     * Requires the review to have ocr_text stored (populated by the listener
     * when SMART_OCR_AGENT_AUTO_FLAG=true).
     */
    public function addExampleFromApprovedReview(AgentReview $review): ?TrainingExample
    {
        $this->requireSaved();

        if (! $review->isApproved()) {
            throw new \InvalidArgumentException('Only approved reviews can be used as training examples.');
        }

        $ocrText = $review->ocr_text ?? null;

        if ($ocrText === null) {
            return null; // No OCR text stored — skip silently
        }

        $groundTruth = $review->extracted_data ?? [];
        if (empty($groundTruth)) return null;

        $example = $this->model->trainingExamples()->create([
            'name'          => "Review #{$review->id}",
            'document_path' => $review->document_path,
            'document_hash' => $review->document_hash,
            'ocr_text'      => $ocrText,
            'ground_truth'  => $groundTruth,
            'source'        => 'approved_review',
            'review_id'     => $review->id,
        ]);

        $this->model->increment('example_count');

        return $example;
    }

    // ── Training ──────────────────────────────────────────────────────────

    /**
     * Run the learning algorithms against all stored training examples.
     *
     * - PatternLearner derives regex patterns for each field.
     * - ClassificationLearner derives classification term weights.
     * - Increments the agent version; deactivates patterns from previous runs.
     * - Persists all learned artefacts to the database.
     */
    public function train(): static
    {
        $this->requireSaved();

        $examples = $this->model->trainingExamples()
            ->get()
            ->map(fn($e) => [
                'ocr_text'     => $e->ocr_text,
                'ground_truth' => $e->ground_truth,
            ])
            ->all();

        if (empty($examples)) {
            throw new \RuntimeException(
                "Agent '{$this->model->name}' has no training examples. Add examples before training."
            );
        }

        // Increment version first so old patterns are deactivated
        $this->model->incrementVersion();
        $this->model->refresh();
        $newVersion = $this->model->version;

        // --- Pattern learning ---
        $threshold   = (float) ($this->model->training_config['pattern_threshold'] ?? 0.5);
        $patLearner  = new PatternLearner(precisionThreshold: $threshold);
        $learnedMap  = $patLearner->learn($examples);

        foreach ($learnedMap as $field => $patterns) {
            foreach ($patterns as $pat) {
                LearnedPattern::create([
                    'trained_agent_id' => $this->model->id,
                    'agent_version'    => $newVersion,
                    'field_name'       => $field,
                    'pattern_type'     => $pat['pattern_type'],
                    'pattern'          => $pat['pattern'],
                    'trigger_terms'    => $pat['trigger_terms'],
                    'precision_score'  => $pat['precision_score'],
                    'recall_score'     => $pat['recall_score'],
                    'sample_count'     => $pat['sample_count'],
                    'hit_count'        => $pat['hit_count'],
                    'is_active'        => true,
                ]);
            }
        }

        // --- Classification learning ---
        $clsLearner = new ClassificationLearner();
        $weights    = $clsLearner->learn($examples, $this->model->document_type);

        // Replace classification weights for this version
        $this->model->classificationWeights()->delete();
        foreach ($weights as $term => $data) {
            ClassificationWeight::create([
                'trained_agent_id' => $this->model->id,
                'agent_version'    => $newVersion,
                'term'             => $term,
                'weight'           => $data['weight'],
                'document_type'    => $this->model->document_type,
                'occurrence_count' => $data['count'],
            ]);
        }

        $this->model->update([
            'trained_at' => now(),
            'status'     => 'active',
        ]);

        return $this;
    }

    // ── Rollback ──────────────────────────────────────────────────────────

    /**
     * Roll the agent back to a previously trained version.
     *
     * Reactivates the learned patterns from that version; deactivates all
     * patterns from newer versions.  Classification weights are NOT rolled
     * back (retrain to restore them).
     *
     * @throws \InvalidArgumentException if that version has no saved patterns
     */
    public function rollback(int $version): static
    {
        $this->requireSaved();
        $this->model->rollbackToVersion($version);
        $this->model->refresh();
        return $this;
    }

    // ── Evaluation ────────────────────────────────────────────────────────

    /**
     * Evaluate the agent against its stored training examples.
     * Returns an EvaluationReport showing per-field accuracy and improvement
     * over the baseline (no learned patterns).
     */
    public function evaluate(): EvaluationReport
    {
        $this->requireSaved();
        return (new ExtractionEvaluator())->evaluate($this->model);
    }

    // ── Accessors ─────────────────────────────────────────────────────────

    public function getModel(): TrainedAgent
    {
        $this->requireSaved();
        return $this->model;
    }

    public function getName(): string
    {
        return $this->name;
    }

    // ── Internal ──────────────────────────────────────────────────────────

    private function requireSaved(): void
    {
        if ($this->model === null) {
            throw new \LogicException(
                "Agent '{$this->name}' has not been saved yet. Call save() first."
            );
        }
    }
}
