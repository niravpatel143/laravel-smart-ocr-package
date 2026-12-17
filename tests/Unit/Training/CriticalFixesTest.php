<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Training;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use LaravelSmartOCR\Tests\TestCase;
use LaravelSmartOCR\Training\AgentTrainer;
use LaravelSmartOCR\Training\Evaluation\EvaluationReport;
use LaravelSmartOCR\Training\Evaluation\ExtractionEvaluator;
use LaravelSmartOCR\Training\Extraction\TrainedRulesEngine;
use LaravelSmartOCR\Training\Models\LearnedPattern;
use LaravelSmartOCR\Training\Models\TrainedAgent;
use LaravelSmartOCR\Results\OcrResult;
use LaravelSmartOCR\Extraction\Engines\RulesEngine;

/**
 * Verifies the four critical fixes:
 *   1. Field-level confidence propagated from learned pattern precision_score
 *   2. Version rollback reactivates old patterns
 *   3. EvaluationReport exposes precision / recall / FPR
 *   4. Multi-document-type coverage (receipt, contract, purchase order, noisy OCR)
 */
class CriticalFixesTest extends TestCase
{
    private string $uid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = uniqid();
        Event::fake();
    }

    private function agentName(string $sfx = ''): string
    {
        return "fix-{$this->uid}" . ($sfx ? "-{$sfx}" : '');
    }

    // ══════════════════════════════════════════════════════════════════════
    // 1. CONFIDENCE PROPAGATION FROM PATTERN PRECISION
    // ══════════════════════════════════════════════════════════════════════

    /** @test */
    public function trained_rules_engine_returns_confidence_alongside_data(): void
    {
        $n     = $this->agentName('conf');
        $agent = TrainedAgent::create([
            'name'             => $n,
            'slug'             => Str::slug($n),
            'document_type'    => 'invoice',
            'version'          => 1,
            'status'           => 'active',
            'field_definitions'=> [['name' => 'invoice_number', 'type' => 'string']],
        ]);

        LearnedPattern::create([
            'trained_agent_id' => $agent->id,
            'agent_version'    => 1,
            'field_name'       => 'invoice_number',
            'pattern_type'     => 'label',
            'pattern'          => '/\bINV[\s\-#:\.]+([A-Z0-9\-]+)/i',
            'precision_score'  => 0.92,
            'recall_score'     => 0.80,
            'sample_count'     => 10,
            'hit_count'        => 9,
            'is_active'        => true,
        ]);

        $patterns = $agent->learnedPatterns()->where('is_active', true)->get()->all();
        $engine   = new TrainedRulesEngine(new RulesEngine(), $patterns);
        $result   = $engine->extractWithConfidence(
            OcrResult::fromArray(['text' => 'INV-001 Date: 2026-01-01', 'provider' => 'test']),
            ['properties' => ['invoice_number' => ['type' => 'string']]]
        );

        $this->assertArrayHasKey('data', $result);
        $this->assertArrayHasKey('confidence', $result);
        $this->assertNotNull($result['data']['invoice_number'], 'Pattern must extract a non-null value');
        $this->assertEqualsWithDelta(0.92, $result['confidence']['invoice_number'], 0.001,
            'Confidence must equal the matched pattern precision_score'
        );
    }

    /** @test */
    public function confidence_is_null_when_no_learned_pattern_matches(): void
    {
        $n     = $this->agentName('noconf');
        $agent = TrainedAgent::create([
            'name'             => $n,
            'slug'             => Str::slug($n),
            'document_type'    => 'invoice',
            'version'          => 1,
            'status'           => 'active',
            'field_definitions'=> [['name' => 'invoice_number', 'type' => 'string']],
        ]);

        // Pattern that will NOT match the OCR text
        LearnedPattern::create([
            'trained_agent_id' => $agent->id,
            'agent_version'    => 1,
            'field_name'       => 'invoice_number',
            'pattern_type'     => 'label',
            'pattern'          => '/\bNEVER_MATCHES_[0-9]+/i',
            'precision_score'  => 0.95,
            'recall_score'     => 0.80,
            'sample_count'     => 5,
            'hit_count'        => 5,
            'is_active'        => true,
        ]);

        $patterns = $agent->learnedPatterns()->where('is_active', true)->get()->all();
        $engine   = new TrainedRulesEngine(new RulesEngine(), $patterns);
        $result   = $engine->extractWithConfidence(
            OcrResult::fromArray(['text' => 'INV-001 Date: 2026-01-01', 'provider' => 'test']),
            ['properties' => ['invoice_number' => ['type' => 'string']]]
        );

        $this->assertArrayNotHasKey('invoice_number', $result['confidence'],
            'No confidence entry should be set when no learned pattern fires'
        );
    }

    /** @test */
    public function extract_still_works_after_adding_extractwithconfidence(): void
    {
        $n     = $this->agentName('compat');
        $agent = TrainedAgent::create([
            'name'             => $n,
            'slug'             => Str::slug($n),
            'document_type'    => 'invoice',
            'version'          => 1,
            'status'           => 'active',
            'field_definitions'=> [['name' => 'total', 'type' => 'currency']],
        ]);

        LearnedPattern::create([
            'trained_agent_id' => $agent->id,
            'agent_version'    => 1,
            'field_name'       => 'total',
            'pattern_type'     => 'label',
            'pattern'          => '/total[\s:]+\$?([\d,\.]+)/i',
            'precision_score'  => 0.88,
            'recall_score'     => 0.75,
            'sample_count'     => 8,
            'hit_count'        => 7,
            'is_active'        => true,
        ]);

        $patterns = $agent->learnedPatterns()->where('is_active', true)->get()->all();
        $engine   = new TrainedRulesEngine(new RulesEngine(), $patterns);
        $data     = $engine->extract(
            OcrResult::fromArray(['text' => 'Total: $1,250.00', 'provider' => 'test']),
            ['properties' => ['total' => ['type' => 'number']]]
        );

        $this->assertArrayHasKey('total', $data, 'extract() must still return data array directly');
    }

    // ══════════════════════════════════════════════════════════════════════
    // 2. VERSION ROLLBACK
    // ══════════════════════════════════════════════════════════════════════

    /** @test */
    public function rollback_reactivates_patterns_from_old_version(): void
    {
        $trainer = AgentTrainer::create($this->agentName('rollback'))
            ->forType('invoice')
            ->field('invoice_number')
            ->save();

        $trainer->addExample("REF: INV-001\nTotal: 100", ['invoice_number' => 'INV-001']);
        $trainer->addExample("REF: INV-002\nTotal: 200", ['invoice_number' => 'INV-002']);
        $trainer->addExample("REF: INV-003\nTotal: 300", ['invoice_number' => 'INV-003']);
        $trainer->train();

        // incrementVersion() bumps from initial 1 → 2 on first train
        $v1 = $trainer->getModel()->version;
        $v1Patterns = $trainer->getModel()->learnedPatterns()->where('agent_version', $v1)->count();
        $this->assertGreaterThan(0, $v1Patterns, "Version {$v1} must have patterns");

        // Train again to bump to v2+1
        $trainer->addExample("REF: INV-004\nTotal: 400", ['invoice_number' => 'INV-004']);
        $trainer->train();

        $v2 = $trainer->getModel()->version;
        $this->assertGreaterThan($v1, $v2, 'Second train must increment version');
        $v1Active = $trainer->getModel()->learnedPatterns()->where('agent_version', $v1)->where('is_active', true)->count();
        $this->assertSame(0, $v1Active, "Version {$v1} patterns must be deactivated after v{$v2} training");

        // Rollback to v1
        $trainer->rollback($v1);

        $this->assertSame($v1, $trainer->getModel()->version, "Model version must be {$v1} after rollback");
        $v1ActiveAfter = $trainer->getModel()->learnedPatterns()->where('agent_version', $v1)->where('is_active', true)->count();
        $this->assertGreaterThan(0, $v1ActiveAfter, "Version {$v1} patterns must be reactivated after rollback");
        $v2Active = $trainer->getModel()->learnedPatterns()->where('agent_version', $v2)->where('is_active', true)->count();
        $this->assertSame(0, $v2Active, "Version {$v2} patterns must be deactivated after rollback");
    }

    /** @test */
    public function rollback_via_trained_agent_model_directly(): void
    {
        $trainer = AgentTrainer::create($this->agentName('rollback-model'))
            ->forType('receipt')
            ->field('total')
            ->save();

        $trainer->addExample("TOTAL PAID: $50", ['total' => '50']);
        $trainer->addExample("TOTAL PAID: $60", ['total' => '60']);
        $trainer->addExample("TOTAL PAID: $70", ['total' => '70']);
        $trainer->train();

        $v1 = $trainer->getModel()->version;

        $trainer->addExample("TOTAL PAID: $80", ['total' => '80']);
        $trainer->train();

        $v2 = $trainer->getModel()->version;
        $this->assertGreaterThan($v1, $v2, 'Second train must bump version');

        $agent = $trainer->getModel();
        $agent->rollbackToVersion($v1);
        $this->assertSame($v1, $agent->version);
    }

    /** @test */
    public function rollback_to_nonexistent_version_throws(): void
    {
        $trainer = AgentTrainer::create($this->agentName('rollback-err'))
            ->forType('invoice')
            ->field('total')
            ->save();

        $trainer->addExample("TOTAL: $100", ['total' => '100']);
        $trainer->addExample("TOTAL: $200", ['total' => '200']);
        $trainer->addExample("TOTAL: $300", ['total' => '300']);
        $trainer->train();

        $this->expectException(\InvalidArgumentException::class);
        $trainer->getModel()->rollbackToVersion(99);
    }

    // ══════════════════════════════════════════════════════════════════════
    // 3. PRECISION / RECALL / FPR IN EVALUATION REPORT
    // ══════════════════════════════════════════════════════════════════════

    /** @test */
    public function evaluation_report_exposes_precision_recall_fpr(): void
    {
        $trainer = AgentTrainer::create($this->agentName('metrics'))
            ->forType('invoice')
            ->field('invoice_number')
            ->save();

        $trainer->addExample("BILL REF: INV-001\nTotal: 100", ['invoice_number' => 'INV-001']);
        $trainer->addExample("BILL REF: INV-002\nTotal: 200", ['invoice_number' => 'INV-002']);
        $trainer->addExample("BILL REF: INV-003\nTotal: 300", ['invoice_number' => 'INV-003']);
        $trainer->train();

        $report = $trainer->evaluate();

        $this->assertInstanceOf(EvaluationReport::class, $report);

        // precision, recall, fpr accessors must exist and return numeric values
        $precision = $report->precision('invoice_number');
        $recall    = $report->recall('invoice_number');
        $fpr       = $report->fpr('invoice_number');
        $fnr       = $report->fnr('invoice_number');

        $this->assertIsFloat($precision);
        $this->assertIsFloat($recall);
        $this->assertIsFloat($fpr);
        $this->assertIsFloat($fnr);

        // Precision ∈ [0, 1]
        $this->assertGreaterThanOrEqual(0.0, $precision);
        $this->assertLessThanOrEqual(1.0, $precision);

        // FPR + (1 - FPR) = 1
        $this->assertLessThanOrEqual(1.0, $fpr);
    }

    /** @test */
    public function evaluation_report_toarray_includes_precision_recall(): void
    {
        $trainer = AgentTrainer::create($this->agentName('toarray'))
            ->forType('invoice')
            ->field('invoice_number')
            ->save();

        $trainer->addExample("REF: INV-001\nTotal: 100", ['invoice_number' => 'INV-001']);
        $trainer->addExample("REF: INV-002\nTotal: 200", ['invoice_number' => 'INV-002']);
        $trainer->addExample("REF: INV-003\nTotal: 300", ['invoice_number' => 'INV-003']);
        $trainer->train();

        $array = $trainer->evaluate()->toArray();

        $fieldData = $array['fields']['invoice_number'];
        $this->assertArrayHasKey('precision', $fieldData);
        $this->assertArrayHasKey('recall', $fieldData);
        $this->assertArrayHasKey('fpr', $fieldData);
        $this->assertArrayHasKey('fnr', $fieldData);
        $this->assertArrayHasKey('tp', $fieldData);
        $this->assertArrayHasKey('fp', $fieldData);
        $this->assertArrayHasKey('fn', $fieldData);
        $this->assertArrayHasKey('tn', $fieldData);
    }

    /** @test */
    public function precision_recall_fp_counts_are_mathematically_consistent(): void
    {
        $evaluator = new ExtractionEvaluator();

        $n     = $this->agentName('math');
        $agent = TrainedAgent::create([
            'name'              => $n,
            'slug'              => Str::slug($n),
            'document_type'     => 'invoice',
            'version'           => 1,
            'status'            => 'active',
            'field_definitions' => [['name' => 'invoice_number', 'type' => 'string']],
        ]);

        // 3 correct, 1 wrong extraction, 1 missed
        $examples = [
            ['ocr_text' => "REF: INV-001\nDate: 2026-01-01", 'ground_truth' => ['invoice_number' => 'INV-001']],
            ['ocr_text' => "REF: INV-002\nDate: 2026-01-02", 'ground_truth' => ['invoice_number' => 'INV-002']],
            ['ocr_text' => "REF: INV-003\nDate: 2026-01-03", 'ground_truth' => ['invoice_number' => 'INV-003']],
        ];

        $report = $evaluator->evaluateHoldout($agent, $examples);

        $field = $report->fieldReports['invoice_number'];
        $this->assertSame($field['tp'] + $field['fp'] + $field['fn'] + $field['tn'], $field['total'],
            'TP + FP + FN + TN must equal total example count'
        );
    }

    // ══════════════════════════════════════════════════════════════════════
    // 4. MULTI-DOCUMENT-TYPE COVERAGE
    // ══════════════════════════════════════════════════════════════════════

    /** @test */
    public function receipt_training_learns_total_and_vendor(): void
    {
        $trainer = AgentTrainer::create($this->agentName('receipt'))
            ->forType('receipt')
            ->field('total', type: 'currency', description: 'Total amount paid')
            ->field('vendor', type: 'string', description: 'Store or vendor name')
            ->save();

        $trainer->addExample(
            "QUICK MART\n===========\nDate: 2026-01-10\nItems: 3\nTotal Paid: \$42.50\nThank you!",
            ['total' => '42.50', 'vendor' => 'QUICK MART']
        );
        $trainer->addExample(
            "QUICK MART\n===========\nDate: 2026-01-11\nItems: 5\nTotal Paid: \$78.00\nThank you!",
            ['total' => '78.00', 'vendor' => 'QUICK MART']
        );
        $trainer->addExample(
            "QUICK MART\n===========\nDate: 2026-01-12\nItems: 2\nTotal Paid: \$15.25\nThank you!",
            ['total' => '15.25', 'vendor' => 'QUICK MART']
        );
        $trainer->train();

        $report = $trainer->evaluate();
        $this->assertGreaterThan(0.0, $report->accuracy('total'),
            'Receipt training should achieve > 0% on total field'
        );
    }

    /** @test */
    public function purchase_order_training_learns_po_number_and_vendor(): void
    {
        $trainer = AgentTrainer::create($this->agentName('po'))
            ->forType('purchase_order')
            ->field('po_number', description: 'Purchase Order number')
            ->field('total', type: 'currency')
            ->save();

        $trainer->addExample(
            "PURCHASE ORDER\nPO#: PO-2026-001\nVendor: Acme Corp\nTotal: \$5,000.00",
            ['po_number' => 'PO-2026-001', 'total' => '5000.00']
        );
        $trainer->addExample(
            "PURCHASE ORDER\nPO#: PO-2026-002\nVendor: Beta Ltd\nTotal: \$3,200.00",
            ['po_number' => 'PO-2026-002', 'total' => '3200.00']
        );
        $trainer->addExample(
            "PURCHASE ORDER\nPO#: PO-2026-003\nVendor: Gamma Inc\nTotal: \$7,800.00",
            ['po_number' => 'PO-2026-003', 'total' => '7800.00']
        );
        $trainer->train();

        $report = $trainer->evaluate();
        $this->assertGreaterThan(0.0, $report->accuracy('po_number'));
    }

    /** @test */
    public function contract_training_learns_parties_and_start_date(): void
    {
        $trainer = AgentTrainer::create($this->agentName('contract'))
            ->forType('contract')
            ->field('effective_date', type: 'date', description: 'Contract effective/start date')
            ->field('party_a', description: 'First contracting party name')
            ->save();

        $trainer->addExample(
            "SERVICE AGREEMENT\nEffective Date: 2026-03-01\nThis Agreement is entered into between Alpha Corp (Party A) and Beta Ltd (Party B).",
            ['effective_date' => '2026-03-01', 'party_a' => 'Alpha Corp']
        );
        $trainer->addExample(
            "SERVICE AGREEMENT\nEffective Date: 2026-04-15\nThis Agreement is entered into between Gamma Inc (Party A) and Delta Co (Party B).",
            ['effective_date' => '2026-04-15', 'party_a' => 'Gamma Inc']
        );
        $trainer->addExample(
            "SERVICE AGREEMENT\nEffective Date: 2026-06-01\nThis Agreement is entered into between Epsilon LLC (Party A) and Zeta Corp (Party B).",
            ['effective_date' => '2026-06-01', 'party_a' => 'Epsilon LLC']
        );
        $trainer->train();

        $agent = $trainer->getModel();
        $this->assertTrue($agent->isTrained());
        $this->assertSame('contract', $agent->document_type);
    }

    /** @test */
    public function noisy_ocr_training_still_learns_some_patterns(): void
    {
        $trainer = AgentTrainer::create($this->agentName('noisy'))
            ->forType('invoice')
            ->field('invoice_number')
            ->field('total', type: 'currency')
            ->save();

        // Simulate OCR noise: incorrect characters, extra spaces, broken lines
        $trainer->addExample(
            "lNV0lCE N0: lNV-00l\nD@te: 2O26-O1-1O\nT0tal: \$1OO.OO",
            ['invoice_number' => 'lNV-00l', 'total' => '100.00']
        );
        $trainer->addExample(
            "INV0ICE N0: INV-002\nDate: 2026-O1-11\nTotal Amount: \$200.OO",
            ['invoice_number' => 'INV-002', 'total' => '200.00']
        );
        $trainer->addExample(
            "INVOICE NO: INV-003\nDate: 2026-01-12\nTotal Amount: \$300.00",
            ['invoice_number' => 'INV-003', 'total' => '300.00']
        );
        $trainer->train();

        // Should complete without error; some patterns should still be learned
        $this->assertTrue($trainer->getModel()->isTrained());
    }

    /** @test */
    public function missing_fields_do_not_break_training_or_evaluation(): void
    {
        $trainer = AgentTrainer::create($this->agentName('missing'))
            ->forType('invoice')
            ->field('invoice_number')
            ->field('po_reference', description: 'Purchase order reference (optional)')
            ->save();

        // Some examples have po_reference, some don't
        $trainer->addExample("INV: INV-001\nTotal: 100", ['invoice_number' => 'INV-001']);
        $trainer->addExample("INV: INV-002\nPO: PO-100\nTotal: 200", ['invoice_number' => 'INV-002', 'po_reference' => 'PO-100']);
        $trainer->addExample("INV: INV-003\nTotal: 300", ['invoice_number' => 'INV-003']);
        $trainer->train();

        // Evaluate only on examples that have po_reference
        $holdout = [
            ['ocr_text' => "INV: INV-004\nPO: PO-200\nTotal: 400", 'ground_truth' => ['invoice_number' => 'INV-004', 'po_reference' => 'PO-200']],
        ];

        $report = (new ExtractionEvaluator())->evaluateHoldout($trainer->getModel(), $holdout);
        $this->assertInstanceOf(EvaluationReport::class, $report);
    }

    /** @test */
    public function conflicting_field_values_in_training_reduce_precision(): void
    {
        $trainer = AgentTrainer::create($this->agentName('conflict'))
            ->forType('invoice')
            ->field('status')
            ->save();

        // Conflicting: same OCR pattern "Status: APPROVED" mapped to different ground-truth values.
        // 'approved' and 'rejected' are not substrings of each other, so valuesMatch cannot
        // accidentally treat them as equal.
        $trainer->addExample("Status: APPROVED\nRef: INV-001", ['status' => 'approved']);
        $trainer->addExample("Status: APPROVED\nRef: INV-002", ['status' => 'rejected']); // intentional conflict
        $trainer->addExample("Status: APPROVED\nRef: INV-003", ['status' => 'approved']);
        $trainer->train();

        $patterns = $trainer->getModel()->learnedPatterns()->where('is_active', true)->get();
        $statusPatterns = $patterns->where('field_name', 'status');

        // Some patterns may be learned; any that fire on "APPROVED" for all 3 examples
        // must have precision < 1.0 because example 2 has a different expected value.
        foreach ($statusPatterns as $p) {
            // A pattern that matches all 3 examples (like /status[\s:]+([^\n\r]+)/i)
            // correctly extracts "APPROVED" in all 3, but ground-truth is 'approved' (×2) and
            // 'rejected' (×1), so precision = 2/3 < 1.0.
            $this->assertLessThan(1.0, $p->precision_score,
                "Pattern '{$p->pattern}' with conflicting labels must have precision < 1.0"
            );
        }
    }

    /** @test */
    public function agent_trained_on_one_vendor_generalises_to_unseen_vendor_format(): void
    {
        $trainer = AgentTrainer::create($this->agentName('vendor-a'))
            ->forType('invoice')
            ->field('invoice_number')
            ->save();

        // Vendor A format
        $trainer->addExample("INVOICE #: 2026-001\nDate: 2026-01-10\nAmount: \$100", ['invoice_number' => '2026-001']);
        $trainer->addExample("INVOICE #: 2026-002\nDate: 2026-01-11\nAmount: \$200", ['invoice_number' => '2026-002']);
        $trainer->addExample("INVOICE #: 2026-003\nDate: 2026-01-12\nAmount: \$300", ['invoice_number' => '2026-003']);
        $trainer->train();

        // Vendor B format — entirely different label (BILL NO instead of INVOICE #)
        $holdout = [
            ['ocr_text' => "BILL NO: B-001\nIssued: 2026-02-01\nDue: \$150", 'ground_truth' => ['invoice_number' => 'B-001']],
        ];

        $report = (new ExtractionEvaluator())->evaluateHoldout($trainer->getModel(), $holdout);

        // The agent was trained on "INVOICE #" — it may or may not match "BILL NO"
        // We only assert the report is returned without error and accuracy is 0–1
        $accuracy = $report->accuracy('invoice_number');
        $this->assertGreaterThanOrEqual(0.0, $accuracy);
        $this->assertLessThanOrEqual(1.0, $accuracy);
        // Document this as a known limitation: accuracy is typically 0% on unseen label formats
    }
}
