<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Training;

use LaravelSmartOCR\Tests\TestCase;
use LaravelSmartOCR\Training\Learning\ClassificationLearner;

class ClassificationLearnerTest extends TestCase
{
    private ClassificationLearner $learner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->learner = new ClassificationLearner(minDocumentFrequency: 0.5);
    }

    /** @test */
    public function it_returns_empty_array_for_no_examples(): void
    {
        $weights = $this->learner->learn([], 'invoice');
        $this->assertSame([], $weights);
    }

    /** @test */
    public function it_extracts_weights_from_consistent_terms(): void
    {
        $examples = [
            ['ocr_text' => "INVOICE\nInvoice No: INV-001\nTotal Amount Due: $500"],
            ['ocr_text' => "INVOICE\nInvoice No: INV-002\nTotal Amount Due: $600"],
            ['ocr_text' => "INVOICE\nInvoice No: INV-003\nTotal Amount Due: $700"],
        ];

        $weights = $this->learner->learn($examples, 'invoice');

        $this->assertNotEmpty($weights);

        // Terms appearing in all examples should have high weights
        $terms = array_keys($weights);
        $this->assertContains('invoice', $terms);
    }

    /** @test */
    public function it_assigns_higher_weights_to_more_frequent_terms(): void
    {
        $examples = [
            ['ocr_text' => "invoice total payment due"],
            ['ocr_text' => "invoice total payment due"],
            ['ocr_text' => "invoice total payment due"],
        ];

        $weights = $this->learner->learn($examples, 'invoice');

        // "invoice" appears in 100% of examples → maximum weight
        $this->assertArrayHasKey('invoice', $weights);
        $this->assertGreaterThan(1.0, $weights['invoice']['weight']);
    }

    /** @test */
    public function it_excludes_terms_below_minimum_document_frequency(): void
    {
        // "rare" only appears in 1 of 3 examples (33%) → below 50% threshold
        $examples = [
            ['ocr_text' => "invoice payment"],
            ['ocr_text' => "invoice payment rare"],
            ['ocr_text' => "invoice payment"],
        ];

        $strictLearner = new ClassificationLearner(minDocumentFrequency: 0.6);
        $weights = $strictLearner->learn($examples, 'invoice');

        $this->assertArrayNotHasKey('rare', $weights);
    }

    /** @test */
    public function it_excludes_stop_words(): void
    {
        $examples = [
            ['ocr_text' => "the invoice and payment for the services"],
            ['ocr_text' => "the invoice and payment for the services"],
        ];

        $weights = $this->learner->learn($examples, 'invoice');

        $this->assertArrayNotHasKey('the', $weights);
        $this->assertArrayNotHasKey('and', $weights);
        $this->assertArrayNotHasKey('for', $weights);
    }

    /** @test */
    public function it_respects_max_terms_limit(): void
    {
        $limitedLearner = new ClassificationLearner(minDocumentFrequency: 0.1, maxTerms: 5);

        $text    = implode(' ', range(1, 50)); // lots of unique "words"
        $examples = [['ocr_text' => $text]];

        $weights = $limitedLearner->learn($examples, 'invoice');
        $this->assertLessThanOrEqual(5, count($weights));
    }

    /** @test */
    public function weights_are_bounded_between_1_and_5(): void
    {
        $examples = [
            ['ocr_text' => "invoice total payment vendor"],
            ['ocr_text' => "invoice total payment vendor"],
        ];

        $weights = $this->learner->learn($examples, 'invoice');

        foreach ($weights as $term => $data) {
            $this->assertGreaterThanOrEqual(1.0, $data['weight'], "Weight for '{$term}' below 1.0");
            $this->assertLessThanOrEqual(5.0, $data['weight'], "Weight for '{$term}' above 5.0");
        }
    }
}
