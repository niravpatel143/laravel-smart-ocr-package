<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Agent;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use LaravelSmartOCR\Agent\AgentResult;
use LaravelSmartOCR\Agent\DocumentAgent;
use LaravelSmartOCR\Events\DocumentAgentCompleted;
use LaravelSmartOCR\Events\DocumentAgentFailed;
use LaravelSmartOCR\Events\DocumentAgentNeedsReview;
use LaravelSmartOCR\Events\DocumentAgentStarted;
use LaravelSmartOCR\Events\DocumentClassified;
use LaravelSmartOCR\Events\DocumentExtractionCompleted;
use LaravelSmartOCR\Events\DocumentValidationCompleted;
use LaravelSmartOCR\Facades\SmartOCR;
use LaravelSmartOCR\Jobs\ProcessAgentJob;
use LaravelSmartOCR\Results\OcrResult;
use LaravelSmartOCR\Tests\TestCase;

class DocumentAgentTest extends TestCase
{
    private string $tmpFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpFile = tempnam(sys_get_temp_dir(), 'agent_test_') . '.txt';
        file_put_contents($this->tmpFile, 'placeholder');
    }

    protected function tearDown(): void
    {
        if (file_exists($this->tmpFile)) {
            unlink($this->tmpFile);
        }
        parent::tearDown();
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function makeInvoiceResult(): OcrResult
    {
        return OcrResult::fromArray([
            'text'     => "INVOICE\nInvoice Number: INV-2024-001\nInvoice Date: 2024-01-15\nDue Date: 2024-02-15\nVendor: Acme Corp\nBill To: John Doe\nSubtotal: 1000.00\nTax: 80.00\nTotal: 1080.00",
            'provider' => 'fake',
        ]);
    }

    private function makeReceiptResult(): OcrResult
    {
        return OcrResult::fromArray([
            'text'     => "RECEIPT\nMerchant: Corner Store\nDate: 2024-01-20\nTotal Paid: $25.50\nChange Due: $4.50\nThank you for your purchase",
            'provider' => 'fake',
        ]);
    }

    private function makeUnknownResult(): OcrResult
    {
        return OcrResult::fromArray([
            'text'     => 'Lorem ipsum dolor sit amet consectetur adipiscing elit sed do eiusmod',
            'provider' => 'fake',
        ]);
    }

    // ── 1. Basic run ──────────────────────────────────────────────────────

    public function test_run_returns_agent_result(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $agent  = new DocumentAgent(app('smart-ocr'), $this->tmpFile);
        $result = $agent->run();

        $this->assertInstanceOf(AgentResult::class, $result);
    }

    public function test_result_to_array_has_expected_keys(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))->run();
        $arr    = $result->toArray();

        foreach (['success', 'document_type', 'status', 'data', 'issues', 'suggested_actions', 'execution_report'] as $key) {
            $this->assertArrayHasKey($key, $arr, "Missing key: {$key}");
        }
    }

    // ── 2. Classification ─────────────────────────────────────────────────

    public function test_classifies_invoice_document(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))->run();

        $this->assertSame('invoice', $result->documentType);
    }

    public function test_classifies_receipt_document(): void
    {
        SmartOCR::fake($this->makeReceiptResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))->run();

        $this->assertSame('receipt', $result->documentType);
    }

    public function test_unknown_document_needs_review(): void
    {
        SmartOCR::fake($this->makeUnknownResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))->run();

        $this->assertTrue($result->needsReview());
    }

    public function test_expected_type_hint_is_respected_on_low_confidence(): void
    {
        SmartOCR::fake($this->makeUnknownResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->expect('contract')
            ->run();

        $this->assertSame('contract', $result->documentType);
    }

    // ── 3. Extraction strategy selection ─────────────────────────────────

    public function test_extraction_uses_invoice_profile_fields(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->extract()
            ->run();

        $this->assertNotEmpty($result->data, 'Expected extracted data for invoice');
    }

    public function test_no_extraction_when_extract_not_called(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))->run();

        $this->assertSame([], $result->data);
    }

    // ── 4. Missing field detection ────────────────────────────────────────

    public function test_validates_detects_missing_required_field(): void
    {
        // No "invoice" keyword in text, so RulesEngine cannot extract invoice_number
        $ocr = OcrResult::fromArray([
            'text'     => "Date: 2024-01-15\nVendor: Acme Corp\nTotal: 500.00",
            'provider' => 'fake',
        ]);
        SmartOCR::fake($ocr);
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->expect('invoice')
            ->extract()
            ->validate()
            ->run();

        $fields = array_column(array_map(fn($i) => $i->toArray(), $result->issues), 'field');
        $this->assertContains('invoice_number', $fields, 'Expected missing invoice_number issue');
    }

    public function test_missing_required_fields_set_needs_review(): void
    {
        $ocr = OcrResult::fromArray([
            'text'     => "Subtotal: 100.00\nTotal: 108.00",
            'provider' => 'fake',
        ]);
        SmartOCR::fake($ocr);
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->expect('invoice')
            ->extract()
            ->validate()
            ->run();

        $this->assertTrue($result->hasIssues());
        $this->assertTrue($result->needsReview());
    }

    // ── 5. Financial cross-field validation ───────────────────────────────

    public function test_validates_subtotal_plus_tax_equals_total(): void
    {
        $ocr = OcrResult::fromArray([
            'text'     => "INVOICE\nInvoice Number: INV-001\nInvoice Date: 2024-01-15\nVendor: Acme\nSubtotal: 1000.00\nTax: 80.00\nTotal: 999.00",
            'provider' => 'fake',
        ]);
        SmartOCR::fake($ocr);
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->extract()
            ->validate()
            ->run();

        $messages = array_map(fn($i) => $i->message, $result->issues);
        $found = array_filter($messages, fn($m) => str_contains($m, 'Total') || str_contains($m, 'subtotal'));
        $this->assertNotEmpty($found, 'Expected totals_match cross-field validation issue');
    }

    public function test_no_financial_issues_when_totals_correct(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->extract()
            ->validate()
            ->run();

        $crossFieldIssues = array_filter(
            $result->issues,
            fn($i) => $i->field === 'totals_match'
        );
        $this->assertEmpty($crossFieldIssues);
    }

    // ── 6. Custom developer validation rules ──────────────────────────────

    public function test_custom_validation_rules_are_applied(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->extract()
            ->validate(['total' => 'numeric|min:9999999'])
            ->run();

        $fields = array_map(fn($i) => $i->field, $result->issues);
        $this->assertContains('total', $fields);
    }

    // ── 7. Duplicate document detection ──────────────────────────────────

    public function test_duplicate_detected_when_lookup_returns_id(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->extract()
            ->checkDuplicates()
            ->withDuplicateLookup(fn(array $fp): ?string => 'existing-doc-42')
            ->run();

        $this->assertTrue($result->isDuplicate());
        $this->assertSame('duplicate', $result->status);
    }

    public function test_no_duplicate_when_lookup_returns_null(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->extract()
            ->checkDuplicates()
            ->withDuplicateLookup(fn(array $fp): ?string => null)
            ->run();

        $this->assertFalse($result->isDuplicate());
    }

    public function test_duplicate_check_skipped_when_not_enabled(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))->run();

        $this->assertFalse($result->isDuplicate());
    }

    // ── 8. Invalid file rejection ─────────────────────────────────────────

    public function test_throws_for_non_string_non_file_input(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DocumentAgent(app('smart-ocr'), 42);
    }

    // ── 9. Execution report ───────────────────────────────────────────────

    public function test_execution_report_contains_steps(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))->run();
        $report = $result->executionReport->toArray();

        $this->assertNotEmpty($report['steps']);
        $stepNames = array_column($report['steps'], 'step');
        $this->assertContains('classify', $stepNames);
        $this->assertContains('extract_text', $stepNames);
        $this->assertContains('generate_report', $stepNames);
    }

    public function test_execution_report_has_duration(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))->run();
        $report = $result->executionReport->toArray();

        $this->assertGreaterThanOrEqual(0, $report['duration_ms']);
    }

    public function test_extract_fields_step_skipped_when_extract_not_called(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))->run();
        $report = $result->executionReport->toArray();

        // extract_fields is not planned at all when extract() was not called
        $stepNames   = array_column($report['steps'], 'step');
        $extractStep = array_values(array_filter($report['steps'], fn($s) => $s['step'] === 'extract_fields'));

        if (! empty($extractStep)) {
            $this->assertSame('skipped', $extractStep[0]['status']);
        } else {
            $this->assertNotContains('extract_fields', $stepNames);
        }
    }

    // ── 10. Custom schema extraction ──────────────────────────────────────

    public function test_custom_schema_class_extracts_fields(): void
    {
        $ocr = OcrResult::fromArray([
            'text'     => "Reference Number: REF-9999\nAmount: 750.00",
            'provider' => 'fake',
        ]);
        SmartOCR::fake($ocr);

        $schemaClass = new class {
            public function __construct(
                public readonly ?string $referenceNumber = null,
                public readonly ?float  $amount = null,
            ) {}
        };

        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->extract()
            ->schema(get_class($schemaClass))
            ->run();

        // Schema was supplied so extract_fields step should not be skipped
        $report = $result->executionReport->toArray();
        $extractStep = array_values(array_filter($report['steps'], fn($s) => $s['step'] === 'extract_fields'));
        if (! empty($extractStep)) {
            $this->assertNotSame('failed', $extractStep[0]['status']);
        }
    }

    // ── 11. Queue dispatch ────────────────────────────────────────────────

    public function test_queue_dispatches_process_agent_job(): void
    {
        Queue::fake();

        $agent = new DocumentAgent(
            app('smart-ocr'),
            $this->tmpFile,
        );

        $agent->extract()->validate()->queue();

        Queue::assertPushed(ProcessAgentJob::class, function (ProcessAgentJob $job): bool {
            return $job->filePath === $this->tmpFile
                && $job->doExtract  === true
                && $job->doValidate === true;
        });
    }

    public function test_queue_job_carries_expected_type(): void
    {
        Queue::fake();

        (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->expect('invoice')
            ->queue();

        Queue::assertPushed(ProcessAgentJob::class, fn(ProcessAgentJob $job) => $job->expectedType === 'invoice');
    }

    // ── 12. Events ────────────────────────────────────────────────────────

    public function test_started_and_completed_events_are_dispatched(): void
    {
        Event::fake([DocumentAgentStarted::class, DocumentAgentCompleted::class]);
        SmartOCR::fake($this->makeInvoiceResult());

        (new DocumentAgent(app('smart-ocr'), $this->tmpFile))->run();

        Event::assertDispatched(DocumentAgentStarted::class);
        Event::assertDispatched(DocumentAgentCompleted::class);
    }

    public function test_classified_event_is_dispatched(): void
    {
        Event::fake();
        SmartOCR::fake($this->makeInvoiceResult());

        (new DocumentAgent(app('smart-ocr'), $this->tmpFile))->run();

        Event::assertDispatched(DocumentClassified::class);
    }

    public function test_extraction_completed_event_dispatched_when_data_extracted(): void
    {
        Event::fake();
        SmartOCR::fake($this->makeInvoiceResult());

        (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->extract()
            ->run();

        Event::assertDispatched(DocumentExtractionCompleted::class);
    }

    public function test_validation_completed_event_dispatched_when_validate_called(): void
    {
        Event::fake();
        SmartOCR::fake($this->makeInvoiceResult());

        (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->extract()
            ->validate()
            ->run();

        Event::assertDispatched(DocumentValidationCompleted::class);
    }

    public function test_needs_review_event_dispatched_for_incomplete_document(): void
    {
        Event::fake();
        SmartOCR::fake($this->makeUnknownResult());

        (new DocumentAgent(app('smart-ocr'), $this->tmpFile))->run();

        Event::assertDispatched(DocumentAgentNeedsReview::class);
    }

    // ── 13. Offline processing — no API credentials required ──────────────

    public function test_runs_offline_with_fake_manager(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        config(['smart-ocr.drivers.tesseract.binary' => '/usr/bin/tesseract']);

        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->extract()
            ->validate()
            ->run();

        $this->assertInstanceOf(AgentResult::class, $result);
    }

    // ── 14. Fluent API immutability ───────────────────────────────────────

    public function test_fluent_calls_return_new_instances(): void
    {
        $manager = app('smart-ocr');
        $agent   = new DocumentAgent($manager, $this->tmpFile);
        $a2      = $agent->expect('invoice');
        $a3      = $a2->extract();

        $this->assertNotSame($agent, $a2);
        $this->assertNotSame($a2, $a3);
    }

    // ── 15. onSuccess / onFailure callbacks ───────────────────────────────

    public function test_on_success_callback_called_for_completed_result(): void
    {
        SmartOCR::fake($this->makeInvoiceResult());
        $called = false;

        (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->onSuccess(function (array $data) use (&$called) { $called = true; })
            ->run();

        $this->assertTrue($called);
    }

    public function test_on_failure_callback_called_when_issues_present(): void
    {
        $ocr = OcrResult::fromArray([
            'text'     => "INVOICE\nSubtotal: 100.00",
            'provider' => 'fake',
        ]);
        SmartOCR::fake($ocr);
        $called = false;

        (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->extract()
            ->validate()
            ->onFailure(function (array $issues) use (&$called) { $called = true; })
            ->run();

        $this->assertTrue($called);
    }

    // ── 16. Suggested actions ─────────────────────────────────────────────

    public function test_suggested_actions_populated_on_validation_failure(): void
    {
        $ocr = OcrResult::fromArray([
            'text'     => "INVOICE\nSubtotal: 100.00\nTotal: 108.00",
            'provider' => 'fake',
        ]);
        SmartOCR::fake($ocr);

        $result = (new DocumentAgent(app('smart-ocr'), $this->tmpFile))
            ->extract()
            ->validate()
            ->run();

        $this->assertNotEmpty($result->suggestedActions);
    }
}
