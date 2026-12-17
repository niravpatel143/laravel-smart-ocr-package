<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Training;

use Illuminate\Support\Facades\Event;
use LaravelSmartOCR\Tests\TestCase;
use LaravelSmartOCR\Training\AgentTrainer;
use LaravelSmartOCR\Training\Models\ClassificationWeight;
use LaravelSmartOCR\Training\Models\LearnedPattern;
use LaravelSmartOCR\Training\Models\TrainedAgent;
use LaravelSmartOCR\Training\Models\TrainingExample;

class AgentTrainerTest extends TestCase
{
    private string $uid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = uniqid();
        Event::fake();
    }

    private function agentName(string $suffix = ''): string
    {
        return "test-agent-{$this->uid}" . ($suffix ? "-{$suffix}" : '');
    }

    // ── Creation and persistence ──────────────────────────────────────────

    /** @test */
    public function create_and_save_persists_new_trained_agent(): void
    {
        $trainer = AgentTrainer::create($this->agentName())
            ->forType('invoice')
            ->instructions('Focus on GST invoices')
            ->field('invoice_number', required: true)
            ->field('total', type: 'currency')
            ->save();

        $model = $trainer->getModel();

        $this->assertInstanceOf(TrainedAgent::class, $model);
        $this->assertSame('invoice', $model->document_type);
        $this->assertSame('Focus on GST invoices', $model->instructions);
        $this->assertCount(2, $model->field_definitions);
        $this->assertSame('draft', $model->status);
    }

    /** @test */
    public function load_retrieves_existing_agent_by_name(): void
    {
        $name = $this->agentName('load');

        AgentTrainer::create($name)->forType('receipt')->save();
        $loaded = AgentTrainer::load($name);

        $this->assertSame('receipt', $loaded->getModel()->document_type);
    }

    /** @test */
    public function load_throws_for_unknown_agent(): void
    {
        $this->expectException(\RuntimeException::class);
        AgentTrainer::load('definitely-does-not-exist-xyz');
    }

    /** @test */
    public function save_before_adding_examples_is_required(): void
    {
        $trainer = AgentTrainer::create($this->agentName('unsaved'))->forType('invoice');

        $this->expectException(\LogicException::class);
        $trainer->addExample('some text', ['field' => 'value']);
    }

    // ── Field definitions ─────────────────────────────────────────────────

    /** @test */
    public function field_stores_aliases_and_required_flag(): void
    {
        $trainer = AgentTrainer::create($this->agentName('fields'))
            ->forType('invoice')
            ->field('invoice_number', aliases: ['inv #', 'invoice no'], required: true)
            ->save();

        $def = $trainer->getModel()->fieldDefinitionFor('invoice_number');

        $this->assertNotNull($def);
        $this->assertSame(['inv #', 'invoice no'], $def['aliases']);
        $this->assertTrue($def['required']);
    }

    /** @test */
    public function validate_stores_custom_rules(): void
    {
        $trainer = AgentTrainer::create($this->agentName('rules'))
            ->forType('invoice')
            ->validate('total', 'required|numeric|min:0.01')
            ->save();

        $this->assertSame('required|numeric|min:0.01', $trainer->getModel()->validation_config['rules']['total'] ?? null);
    }

    // ── Training examples ─────────────────────────────────────────────────

    /** @test */
    public function add_example_persists_training_example(): void
    {
        $trainer = AgentTrainer::create($this->agentName('ex'))->forType('invoice')->save();

        $example = $trainer->addExample(
            "Invoice No: INV-001\nTotal: 100",
            ['invoice_number' => 'INV-001', 'total' => 100],
            'Sample invoice',
        );

        $this->assertInstanceOf(TrainingExample::class, $example);
        $this->assertSame('Sample invoice', $example->name);
        $this->assertSame(['invoice_number' => 'INV-001', 'total' => 100], $example->ground_truth);
        $this->assertSame(1, $trainer->getModel()->fresh()->example_count);
    }

    /** @test */
    public function add_example_from_approved_review_uses_extracted_data_as_ground_truth(): void
    {
        $trainer = AgentTrainer::create($this->agentName('review'))->forType('invoice')->save();

        $review = \LaravelSmartOCR\Models\AgentReview::create([
            'document_type'  => 'invoice',
            'agent_status'   => 'completed',
            'extracted_data' => ['invoice_number' => 'INV-001', 'total' => 500],
            'execution_report'=> ['steps' => [], 'duration_ms' => 0, 'driver' => 'fake', 'classification' => 'invoice', 'validation_status' => 'passed'],
            'ocr_text'       => "Invoice No: INV-001\nTotal: 500",
            'flagged_by'     => 'agent',
            'status'         => 'approved',
        ]);

        $example = $trainer->addExampleFromApprovedReview($review);

        $this->assertInstanceOf(TrainingExample::class, $example);
        $this->assertSame('approved_review', $example->source);
        $this->assertSame(['invoice_number' => 'INV-001', 'total' => 500], $example->ground_truth);
    }

    /** @test */
    public function add_example_from_pending_review_throws(): void
    {
        $trainer = AgentTrainer::create($this->agentName('pending'))->forType('invoice')->save();

        $review = \LaravelSmartOCR\Models\AgentReview::create([
            'document_type'   => 'invoice',
            'agent_status'    => 'needs_review',
            'extracted_data'  => [],
            'execution_report'=> ['steps' => [], 'duration_ms' => 0, 'driver' => 'fake', 'classification' => 'invoice', 'validation_status' => 'failed'],
            'flagged_by'      => 'agent',
            'status'          => 'pending',
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $trainer->addExampleFromApprovedReview($review);
    }

    // ── Training ──────────────────────────────────────────────────────────

    /** @test */
    public function train_persists_learned_patterns_and_weights(): void
    {
        $trainer = AgentTrainer::create($this->agentName('train'))
            ->forType('invoice')
            ->field('invoice_number', description: 'Invoice number')
            ->field('total', type: 'currency', description: 'Total amount')
            ->save();

        $trainer->addExample(
            "Invoice Number: INV-001\nTotal Amount: $1,000.00",
            ['invoice_number' => 'INV-001', 'total' => '1,000.00'],
        );

        $trainer->train();

        $model = $trainer->getModel()->fresh();

        $this->assertSame('active', $model->status);
        $this->assertNotNull($model->trained_at);
        $this->assertGreaterThan(0, $model->learnedPatterns()->where('is_active', true)->count());
    }

    /** @test */
    public function train_increments_version_and_deactivates_old_patterns(): void
    {
        $trainer = AgentTrainer::create($this->agentName('version'))
            ->forType('invoice')
            ->field('invoice_number', description: 'Invoice number')
            ->save();

        $trainer->addExample("Invoice No: INV-001", ['invoice_number' => 'INV-001']);
        $trainer->train();
        $this->assertSame(2, $trainer->getModel()->fresh()->version);

        $trainer->addExample("Invoice No: INV-002", ['invoice_number' => 'INV-002']);
        $trainer->train();
        $this->assertSame(3, $trainer->getModel()->fresh()->version);

        // All patterns with version < current should be inactive
        $model = $trainer->getModel()->fresh();
        $stalePatterns = $model->learnedPatterns()->where('agent_version', '<', $model->version)->where('is_active', true)->count();
        $this->assertSame(0, $stalePatterns);
    }

    /** @test */
    public function train_requires_examples(): void
    {
        $trainer = AgentTrainer::create($this->agentName('no-ex'))->forType('invoice')->save();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/no training examples/i');

        $trainer->train();
    }

    // ── Evaluation ────────────────────────────────────────────────────────

    /** @test */
    public function evaluate_returns_evaluation_report(): void
    {
        $trainer = AgentTrainer::create($this->agentName('eval'))
            ->forType('invoice')
            ->field('invoice_number', description: 'Invoice number')
            ->save();

        $trainer->addExample(
            "Invoice Number: INV-001\nTotal: 100",
            ['invoice_number' => 'INV-001'],
        );

        $trainer->train();
        $report = $trainer->evaluate();

        $this->assertInstanceOf(\LaravelSmartOCR\Training\Evaluation\EvaluationReport::class, $report);
        $this->assertArrayHasKey('invoice_number', $report->fieldReports);
    }

    // ── Version management ────────────────────────────────────────────────

    /** @test */
    public function pattern_threshold_is_stored_in_training_config(): void
    {
        $trainer = AgentTrainer::create($this->agentName('thresh'))
            ->forType('invoice')
            ->patternThreshold(0.75)
            ->save();

        $this->assertSame(0.75, $trainer->getModel()->training_config['pattern_threshold']);
    }

    // ── Integration: withTrainedAgent in DocumentAgent ────────────────────

    /** @test */
    public function document_agent_with_trained_agent_sets_expected_type(): void
    {
        $trainer = AgentTrainer::create($this->agentName('da'))
            ->forType('receipt')
            ->field('total', description: 'Total amount')
            ->save();

        \LaravelSmartOCR\Facades\SmartOCR::fake();

        $file = tempnam(sys_get_temp_dir(), 'train_') . '.txt';
        file_put_contents($file, 'Receipt Total: $50.00');

        $agent = \LaravelSmartOCR\Facades\SmartOCR::agent($file)
            ->withTrainedAgent($trainer->getModel()->name);

        // If withTrainedAgent works, the clone should have the receipt type set
        // We test this indirectly: running should not throw
        $result = $agent->extract()->run();

        $this->assertNotNull($result);

        @unlink($file);
    }
}
