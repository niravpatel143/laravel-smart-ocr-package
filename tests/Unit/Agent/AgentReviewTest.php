<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Agent;

use Illuminate\Support\Facades\Event;
use LaravelSmartOCR\Agent\AgentResult;
use LaravelSmartOCR\Agent\Reports\ExecutionReport;
use LaravelSmartOCR\Events\AgentReviewFlagged;
use LaravelSmartOCR\Events\AgentReviewResolved;
use LaravelSmartOCR\Events\DocumentAgentCompleted;
use LaravelSmartOCR\Facades\SmartOCR;
use LaravelSmartOCR\Listeners\FlagAgentResultForReview;
use LaravelSmartOCR\Models\AgentReview;
use LaravelSmartOCR\Tests\TestCase;

class AgentReviewTest extends TestCase
{
    // ── Helpers ───────────────────────────────────────────────────────────

    private function makeResult(string $status = 'needs_review', array $issues = []): AgentResult
    {
        $report = new ExecutionReport([], 0.0, 'fake', 'invoice', 'passed');
        return new AgentResult(
            documentType:    'invoice',
            status:          $status,
            data:            ['invoice_number' => 'INV-001', 'total' => 100.0],
            issues:          $issues,
            suggestedActions: [],
            executionReport: $report,
        );
    }

    // ── AgentReview model ─────────────────────────────────────────────────

    /** @test */
    public function it_creates_an_agent_review_from_a_result(): void
    {
        Event::fake();

        $result = $this->makeResult('needs_review');
        $review = AgentReview::createFromResult($result, filePath: '', reason: 'low confidence');

        $this->assertInstanceOf(AgentReview::class, $review);
        $this->assertSame('pending', $review->status);
        $this->assertSame('needs_review', $review->agent_status);
        $this->assertSame('invoice', $review->document_type);
        $this->assertSame('low confidence', $review->reason);
        $this->assertSame('agent', $review->flagged_by);
    }

    /** @test */
    public function it_dispatches_agent_review_flagged_event_on_creation(): void
    {
        Event::fake();

        $result = $this->makeResult('needs_review');
        AgentReview::createFromResult($result);

        Event::assertDispatched(AgentReviewFlagged::class, function (AgentReviewFlagged $event) use ($result) {
            return $event->result === $result
                && $event->review instanceof AgentReview;
        });
    }

    /** @test */
    public function it_stores_extracted_data_and_execution_report(): void
    {
        Event::fake();

        $result = $this->makeResult('needs_review');
        $review = AgentReview::createFromResult($result);

        $this->assertEquals(['invoice_number' => 'INV-001', 'total' => 100.0], $review->extracted_data);
        $this->assertIsArray($review->execution_report);
    }

    // ── Status transitions ────────────────────────────────────────────────

    /** @test */
    public function approve_transitions_status_and_dispatches_event(): void
    {
        Event::fake();

        $result = $this->makeResult('needs_review');
        $review = AgentReview::createFromResult($result);
        $review->approve(reviewerId: 'user-99', notes: 'looks fine');

        $this->assertSame('approved', $review->status);
        $this->assertSame('user-99', $review->reviewer_id);
        $this->assertSame('looks fine', $review->reviewer_notes);
        $this->assertNotNull($review->reviewed_at);

        Event::assertDispatched(AgentReviewResolved::class, fn($e) => $e->review->id === $review->id);
    }

    /** @test */
    public function reject_transitions_status_and_dispatches_event(): void
    {
        Event::fake();

        $result = $this->makeResult('needs_review');
        $review = AgentReview::createFromResult($result);
        $review->reject(reviewerId: 'user-99', notes: 'bad data');

        $this->assertSame('rejected', $review->status);

        Event::assertDispatched(AgentReviewResolved::class);
    }

    /** @test */
    public function state_helpers_reflect_current_status(): void
    {
        Event::fake();

        $result = $this->makeResult();
        $review = AgentReview::createFromResult($result);

        $this->assertTrue($review->isPending());
        $this->assertFalse($review->isApproved());
        $this->assertFalse($review->isRejected());
        $this->assertFalse($review->isResolved());

        $review->approve();

        $this->assertFalse($review->isPending());
        $this->assertTrue($review->isApproved());
        $this->assertTrue($review->isResolved());
    }

    // ── Scopes ────────────────────────────────────────────────────────────

    /** @test */
    public function pending_scope_returns_only_pending_reviews(): void
    {
        Event::fake();

        AgentReview::createFromResult($this->makeResult('needs_review'))->approve();
        AgentReview::createFromResult($this->makeResult('needs_review'));

        $this->assertSame(1, AgentReview::pending()->count());
    }

    /** @test */
    public function for_type_scope_filters_by_document_type(): void
    {
        Event::fake();

        AgentReview::createFromResult($this->makeResult('needs_review'));

        $report = new ExecutionReport([], 0.0, 'fake', 'receipt', 'passed');
        $other  = new AgentResult('receipt', 'needs_review', [], [], [], $report);
        AgentReview::createFromResult($other);

        $this->assertSame(1, AgentReview::forType('invoice')->count());
        $this->assertSame(1, AgentReview::forType('receipt')->count());
    }

    // ── tryCreate ─────────────────────────────────────────────────────────

    /** @test */
    public function try_create_returns_null_instead_of_throwing(): void
    {
        Event::fake();

        // Drop the table so an exception is thrown internally
        \Illuminate\Support\Facades\Schema::dropIfExists('agent_reviews');

        $result = $this->makeResult('needs_review');
        $review = AgentReview::tryCreate($result);

        $this->assertNull($review);
    }

    // ── AgentResult::flag() ───────────────────────────────────────────────

    /** @test */
    public function agent_result_flag_method_creates_review_record(): void
    {
        Event::fake();

        $result = $this->makeResult('needs_review');
        $review = $result->flag(reason: 'manual flag', flaggedBy: 'developer');

        $this->assertInstanceOf(AgentReview::class, $review);
        $this->assertSame('developer', $review->flagged_by);
        $this->assertSame('manual flag', $review->reason);
    }

    // ── Listener ─────────────────────────────────────────────────────────

    /** @test */
    public function listener_creates_review_when_auto_flag_enabled(): void
    {
        Event::fake([AgentReviewFlagged::class, AgentReviewResolved::class]);

        config(['smart-ocr.agent.review.auto_flag' => true]);

        $result   = $this->makeResult('needs_review');
        $listener = new FlagAgentResultForReview();
        $listener->handle(new DocumentAgentCompleted($result));

        $this->assertSame(1, AgentReview::count());
    }

    /** @test */
    public function listener_skips_review_when_auto_flag_disabled(): void
    {
        config(['smart-ocr.agent.review.auto_flag' => false]);

        $result   = $this->makeResult('needs_review');
        $listener = new FlagAgentResultForReview();
        $listener->handle(new DocumentAgentCompleted($result));

        $this->assertSame(0, AgentReview::count());
    }

    /** @test */
    public function listener_ignores_completed_results(): void
    {
        config(['smart-ocr.agent.review.auto_flag' => true]);

        $result   = $this->makeResult('completed');
        $listener = new FlagAgentResultForReview();
        $listener->handle(new DocumentAgentCompleted($result));

        $this->assertSame(0, AgentReview::count());
    }

    /** @test */
    public function listener_handles_failed_and_partially_completed(): void
    {
        Event::fake([AgentReviewFlagged::class, AgentReviewResolved::class]);

        config(['smart-ocr.agent.review.auto_flag' => true]);

        $listener = new FlagAgentResultForReview();

        $listener->handle(new DocumentAgentCompleted($this->makeResult('failed')));
        $listener->handle(new DocumentAgentCompleted($this->makeResult('partially_completed')));

        $this->assertSame(2, AgentReview::count());
    }

    // ── DocumentAgent::autoFlag() ─────────────────────────────────────────

    /** @test */
    public function document_agent_auto_flag_method_is_fluent_and_immutable(): void
    {
        SmartOCR::fake();

        $file  = tempnam(sys_get_temp_dir(), 'agent_') . '.txt';
        file_put_contents($file, 'placeholder');

        $agent  = SmartOCR::agent($file);
        $cloned = $agent->autoFlag();

        $this->assertNotSame($agent, $cloned);

        @unlink($file);
    }
}
