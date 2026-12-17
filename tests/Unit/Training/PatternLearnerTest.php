<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Training;

use LaravelSmartOCR\Tests\TestCase;
use LaravelSmartOCR\Training\Learning\PatternLearner;

class PatternLearnerTest extends TestCase
{
    private PatternLearner $learner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->learner = new PatternLearner(precisionThreshold: 0.5);
    }

    // ── Core learning ─────────────────────────────────────────────────────

    /** @test */
    public function it_learns_a_prefix_pattern_from_a_single_example(): void
    {
        $examples = [
            [
                'ocr_text'    => "ACME Corp\nInvoice No: INV-001\nDate: 2024-01-15\nTotal: $1,000.00",
                'ground_truth'=> ['invoice_number' => 'INV-001'],
            ],
        ];

        $patterns = $this->learner->learn($examples);

        $this->assertArrayHasKey('invoice_number', $patterns);
        $this->assertNotEmpty($patterns['invoice_number']);

        // The best pattern should match the training text
        $bestPattern = $patterns['invoice_number'][0]['pattern'];
        $this->assertSame(1, @preg_match($bestPattern, "Invoice No: INV-001", $m));
        $this->assertStringContainsString('INV-001', $m[1] ?? '');
    }

    /** @test */
    public function it_scores_patterns_with_measurable_precision(): void
    {
        $examples = [
            ['ocr_text' => "Invoice No: INV-001\nTotal: 100",   'ground_truth' => ['invoice_number' => 'INV-001']],
            ['ocr_text' => "Invoice No: INV-002\nTotal: 200",   'ground_truth' => ['invoice_number' => 'INV-002']],
            ['ocr_text' => "Invoice No: INV-003\nTotal: 300",   'ground_truth' => ['invoice_number' => 'INV-003']],
        ];

        $patterns = $this->learner->learn($examples);

        $this->assertNotEmpty($patterns['invoice_number'] ?? []);
        $best = $patterns['invoice_number'][0];
        $this->assertGreaterThanOrEqual(0.5, $best['precision_score']);
        $this->assertSame(3, $best['sample_count']);
    }

    /** @test */
    public function it_learns_patterns_for_non_standard_field_labels(): void
    {
        // "vendor_tax_id" field — but document uses "Supplier Tax ID:" label
        // Default RulesEngine would look for "vendor" keyword and fail
        $examples = [
            [
                'ocr_text'    => "SUPPLIER DETAILS\nSupplier Tax ID: 12-3456789\nAddress: 123 Main St",
                'ground_truth'=> ['vendor_tax_id' => '12-3456789'],
            ],
        ];

        $patterns = $this->learner->learn($examples);

        $this->assertNotEmpty($patterns['vendor_tax_id'] ?? []);

        // The learned pattern should extract the value correctly
        $found = false;
        $text  = "Supplier Tax ID: 12-3456789";
        foreach ($patterns['vendor_tax_id'] as $pat) {
            if (@preg_match($pat['pattern'], $text, $m) && str_contains($m[1] ?? '', '12-3456789')) {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'No learned pattern can extract the vendor_tax_id from the training text.');
    }

    /** @test */
    public function it_discards_low_precision_patterns(): void
    {
        // Training data where label is inconsistent across examples
        // — no single label appears in all examples so precision stays low
        $examples = [
            ['ocr_text' => "Alpha Label: VALUE-A\nOther: x", 'ground_truth' => ['ref' => 'VALUE-A']],
            ['ocr_text' => "Beta Label: VALUE-B\nOther: y",  'ground_truth' => ['ref' => 'VALUE-B']],
            ['ocr_text' => "Gamma Label: VALUE-C\nOther: z", 'ground_truth' => ['ref' => 'VALUE-C']],
        ];

        // Raise threshold to 0.9 to force exclusion of low-precision patterns
        $strictLearner = new PatternLearner(precisionThreshold: 0.9);
        $patterns = $strictLearner->learn($examples);

        // With a very high threshold, inconsistent labels should not make the cut
        foreach ($patterns['ref'] ?? [] as $pat) {
            $this->assertGreaterThanOrEqual(0.9, $pat['precision_score']);
        }
    }

    /** @test */
    public function it_handles_multiple_fields_simultaneously(): void
    {
        $examples = [
            [
                'ocr_text'    => "Invoice No: INV-001\nTotal Amount: $1,000\nDate: 2024-01-15",
                'ground_truth'=> ['invoice_number' => 'INV-001', 'total' => '1,000', 'date' => '2024-01-15'],
            ],
        ];

        $patterns = $this->learner->learn($examples);

        $this->assertArrayHasKey('invoice_number', $patterns);
        $this->assertArrayHasKey('total', $patterns);
        $this->assertArrayHasKey('date', $patterns);
    }

    /** @test */
    public function it_returns_patterns_sorted_by_precision_descending(): void
    {
        $examples = [
            ['ocr_text' => "Invoice Number: INV-001\nSomething else: foo", 'ground_truth' => ['num' => 'INV-001']],
            ['ocr_text' => "Invoice Number: INV-002\nSomething else: foo", 'ground_truth' => ['num' => 'INV-002']],
        ];

        $patterns = $this->learner->learn($examples);

        if (count($patterns['num'] ?? []) > 1) {
            $precisions = array_column($patterns['num'], 'precision_score');
            $sorted     = $precisions;
            rsort($sorted);
            $this->assertSame($sorted, $precisions, 'Patterns should be sorted by precision descending');
        }

        $this->assertTrue(true); // passes if only 1 pattern
    }

    /** @test */
    public function it_returns_empty_array_for_empty_examples(): void
    {
        $patterns = $this->learner->learn([]);
        $this->assertSame([], $patterns);
    }

    /** @test */
    public function it_skips_null_and_empty_values_in_ground_truth(): void
    {
        $examples = [
            ['ocr_text' => "Invoice No: INV-001", 'ground_truth' => ['invoice_number' => null, 'other' => '']],
        ];

        $patterns = $this->learner->learn($examples);
        $this->assertEmpty($patterns);
    }

    // ── Value matching ────────────────────────────────────────────────────

    /** @test */
    public function values_match_handles_whitespace_and_currency_normalization(): void
    {
        $this->assertTrue($this->learner->valuesMatch('1,000.00', '1000.00'));
        $this->assertTrue($this->learner->valuesMatch('$1,000', '1000'));
        $this->assertTrue($this->learner->valuesMatch(' INV-001 ', 'INV-001'));
        $this->assertFalse($this->learner->valuesMatch('INV-002', 'INV-001'));
    }
}
