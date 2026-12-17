<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Training;

use Illuminate\Support\Facades\Event;
use LaravelSmartOCR\Tests\TestCase;
use LaravelSmartOCR\Training\AgentTrainer;
use LaravelSmartOCR\Training\Evaluation\EvaluationReport;
use LaravelSmartOCR\Training\Evaluation\ExtractionEvaluator;
use LaravelSmartOCR\Training\Models\TrainedAgent;

class ExtractionEvaluatorTest extends TestCase
{
    // ── Helpers ───────────────────────────────────────────────────────────

    private function createAgent(string $name, array $fields): TrainedAgent
    {
        return TrainedAgent::create([
            'name'             => $name,
            'slug'             => \Illuminate\Support\Str::slug($name),
            'document_type'    => 'invoice',
            'status'           => 'draft',
            'version'          => 1,
            'field_definitions'=> $fields,
            'training_config'  => ['pattern_threshold' => 0.4],
        ]);
    }

    // ── EvaluationReport basics ───────────────────────────────────────────

    /** @test */
    public function evaluation_report_exposes_per_field_accuracy(): void
    {
        $report = new EvaluationReport(
            agentName:       'test',
            documentType:    'invoice',
            version:         1,
            fieldReports:    ['invoice_number' => ['accuracy' => 0.9, 'correct' => 9, 'total' => 10]],
            overallAccuracy: 0.9,
            baselineReport:  ['invoice_number' => ['accuracy' => 0.4, 'correct' => 4, 'total' => 10]],
        );

        $this->assertSame(0.9, $report->accuracy('invoice_number'));
        $this->assertSame(0.4, $report->baselineAccuracy('invoice_number'));
        $this->assertEqualsWithDelta(0.5, $report->improvement('invoice_number'), 0.001);
        $this->assertSame(['invoice_number'], $report->improvedFields());
    }

    /** @test */
    public function evaluation_report_to_array_includes_improvement_delta(): void
    {
        $report = new EvaluationReport(
            agentName:       'test',
            documentType:    'invoice',
            version:         1,
            fieldReports:    ['total' => ['accuracy' => 1.0, 'correct' => 2, 'total' => 2]],
            overallAccuracy: 1.0,
            baselineReport:  ['total' => ['accuracy' => 0.5, 'correct' => 1, 'total' => 2]],
        );

        $arr = $report->toArray();
        $this->assertArrayHasKey('overall_improvement', $arr);
        $this->assertArrayHasKey('improvement', $arr['fields']['total']);
    }

    // ── Measurable improvement via training ───────────────────────────────

    /**
     * This is the core test that proves learning works.
     *
     * We use a field label that the default RulesEngine cannot extract
     * (because the document says "Supplier Tax ID" but the field is named
     * "vendor_tax_id"), train the agent with examples, and verify that
     * the trained engine achieves higher accuracy than the baseline.
     *
     * @test
     */
    public function trained_agent_achieves_higher_extraction_accuracy_than_baseline(): void
    {
        Event::fake();

        // "party_a_signatory" has keywords: ['party', 'signatory']
        // The document text uses "SIGNED BY:" — neither 'party' nor 'signatory' appears.
        // The default RulesEngine will return null for this field every time.
        // After training the PatternLearner will learn "/\bsigned\s+by\b/i" → 100% accuracy.
        $trainer = AgentTrainer::create('eval-test-agent-' . uniqid())
            ->forType('contract')
            ->field('party_a_signatory', description: 'Primary party signatory name')
            ->save();

        $examples = [
            [
                'text'  => "CONTRACT AGREEMENT\nSIGNED BY: Alice Johnson\nDate: 2024-01-15",
                'truth' => ['party_a_signatory' => 'Alice Johnson'],
            ],
            [
                'text'  => "SERVICE AGREEMENT\nSIGNED BY: Bob Williams\nDate: 2024-02-10",
                'truth' => ['party_a_signatory' => 'Bob Williams'],
            ],
            [
                'text'  => "PURCHASE AGREEMENT\nSIGNED BY: Carol Davis\nDate: 2024-03-05",
                'truth' => ['party_a_signatory' => 'Carol Davis'],
            ],
        ];

        foreach ($examples as $ex) {
            $trainer->addExample($ex['text'], $ex['truth']);
        }

        // Evaluate BEFORE training — baseline uses only field-name keywords
        // "party" and "signatory" do not appear in the text → baseline accuracy = 0%
        $evaluator    = new ExtractionEvaluator();
        $beforeReport = $evaluator->evaluate($trainer->getModel());
        $baselineAcc  = $beforeReport->baselineAccuracy('party_a_signatory');

        $this->assertEquals(0.0, $baselineAcc,
            "Baseline should be 0% because the document label does not match field keywords"
        );

        // Train the agent
        $trainer->train();

        // Evaluate AFTER training — learned pattern should match "SIGNED BY:"
        $afterReport = $evaluator->evaluate($trainer->getModel());
        $trainedAcc  = $afterReport->accuracy('party_a_signatory');

        $this->assertGreaterThan(
            $baselineAcc,
            $trainedAcc,
            "Trained accuracy ({$trainedAcc}) must be greater than baseline (0%) for party_a_signatory"
        );

        // Overall improvement is positive
        $this->assertGreaterThan(
            $afterReport->baselineOverallAccuracy(),
            $afterReport->overallAccuracy,
            'Overall accuracy should improve after training'
        );
    }

    /** @test */
    public function evaluator_throws_when_no_examples_stored(): void
    {
        $agent = $this->createAgent('no-examples-agent-' . uniqid(), [
            ['name' => 'invoice_number', 'type' => 'string', 'description' => 'Invoice number'],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/no training examples/i');

        (new ExtractionEvaluator())->evaluate($agent);
    }

    /** @test */
    public function evaluator_handles_examples_passed_directly(): void
    {
        Event::fake();

        $agent = $this->createAgent('direct-eval-agent-' . uniqid(), [
            ['name' => 'invoice_number', 'type' => 'string', 'description' => 'Invoice number'],
        ]);

        $examples = [
            [
                'ocr_text'    => "Invoice No: INV-001\nTotal: 100",
                'ground_truth'=> ['invoice_number' => 'INV-001'],
            ],
        ];

        $report = (new ExtractionEvaluator())->evaluate($agent, $examples);

        $this->assertInstanceOf(EvaluationReport::class, $report);
        $this->assertArrayHasKey('invoice_number', $report->fieldReports);
    }
}
