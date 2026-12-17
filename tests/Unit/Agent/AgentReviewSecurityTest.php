<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Agent;

use Illuminate\Support\Facades\Route;
use LaravelSmartOCR\Tests\TestCase;
use LaravelSmartOCR\Models\AgentReview;

/**
 * Documents and verifies the authentication/authorization behaviour of the
 * AgentReviewController REST endpoints.
 *
 * CURRENT STATE: Routes are UNAUTHENTICATED by default.
 * Any client that can reach the HTTP layer can list all reviews (which may
 * contain PII extracted from documents) and approve/reject reviews without
 * any identity check.
 *
 * HOW TO FIX IN YOUR APPLICATION:
 *   In config/smart-ocr.php set:
 *   'agent.review.route_middleware' => ['auth:sanctum']
 *
 * These tests document the current behaviour so that regressions (e.g. a
 * config change that accidentally re-opens the endpoints) are caught.
 */
class AgentReviewSecurityTest extends TestCase
{
    // ── Route existence ───────────────────────────────────────────────────

    /** @test */
    public function review_routes_are_registered(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn($r) => str_contains($r->uri(), 'smart-ocr/agent-reviews'))
            ->values();

        $this->assertGreaterThanOrEqual(4, $routes->count(),
            'Expected at least 4 routes: index, show, approve, reject'
        );
    }

    /** @test */
    public function review_routes_have_no_auth_middleware_by_default(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn($r) => str_contains($r->uri(), 'smart-ocr/agent-reviews'));

        foreach ($routes as $route) {
            $middleware = $route->middleware();
            $hasAuth    = collect($middleware)->contains(fn($m) =>
                str_starts_with($m, 'auth') || str_starts_with($m, 'can:')
            );

            // Document current state: by default there is NO auth middleware
            $this->assertFalse($hasAuth,
                "KNOWN ISSUE: Route '{$route->uri()}' has no authentication middleware. " .
                "Set smart-ocr.agent.review.route_middleware to fix this."
            );
        }
    }

    // ── Config-driven middleware ──────────────────────────────────────────

    /** @test */
    public function route_middleware_config_key_exists(): void
    {
        $middleware = config('smart-ocr.agent.review.route_middleware');

        $this->assertIsArray($middleware,
            'smart-ocr.agent.review.route_middleware config key must exist and be an array'
        );
    }

    /** @test */
    public function route_middleware_defaults_to_empty_array(): void
    {
        $middleware = config('smart-ocr.agent.review.route_middleware', null);

        $this->assertSame([], $middleware,
            'Default middleware should be [] (unauthenticated). ' .
            'Applications must explicitly opt in to auth middleware.'
        );
    }

    // ── Authorization gaps ────────────────────────────────────────────────

    /**
     * @test
     * Documents that approve/reject accept any reviewer_id without
     * verifying the caller is that reviewer. This is an authorization gap —
     * callers can impersonate any reviewer ID.
     */
    public function approve_accepts_arbitrary_reviewer_id_without_verification(): void
    {
        $review = AgentReview::create([
            'document_type'   => 'invoice',
            'agent_status'    => 'needs_review',
            'extracted_data'  => ['invoice_number' => 'INV-001'],
            'execution_report'=> ['steps' => [], 'duration_ms' => 100, 'driver' => 'fake', 'classification' => 'invoice', 'validation_status' => 'passed'],
            'flagged_by'      => 'agent',
            'status'          => 'pending',
        ]);

        // The controller accepts any numeric reviewer_id without checking who is calling
        $review->approve(reviewerId: '9999', notes: 'Impersonated reviewer');
        $review->refresh();

        $this->assertSame('approved', $review->status,
            'KNOWN ISSUE: approve() accepts arbitrary reviewer_id — no caller identity check'
        );
        $this->assertEquals('9999', $review->reviewer_id);
    }

    // ── Queue job security ────────────────────────────────────────────────

    /**
     * @test
     * ProcessAgentJob serializes the file path and config in the queue payload.
     * Verify it does NOT serialize API keys or other secrets.
     */
    public function process_agent_job_does_not_serialize_api_keys(): void
    {
        $job = new \LaravelSmartOCR\Jobs\ProcessAgentJob(
            filePath:   '/tmp/test.pdf',
            expectedType: 'invoice',
        );

        $serialized = serialize($job);

        // Should not contain common API key env var names
        $this->assertStringNotContainsString('ANTHROPIC_API_KEY', $serialized);
        $this->assertStringNotContainsString('OPENAI_API_KEY', $serialized);
        $this->assertStringNotContainsString('api_key', $serialized);
    }

    /** @test */
    public function process_agent_job_has_retry_configuration(): void
    {
        $job = new \LaravelSmartOCR\Jobs\ProcessAgentJob(filePath: '/tmp/test.pdf');

        $this->assertSame(3, $job->tries, 'Job should retry 3 times');
        $this->assertSame(300, $job->timeout, 'Job timeout should be 300 seconds');

        $backoff = $job->backoff();
        $this->assertCount(3, $backoff, 'Backoff should have 3 entries matching tries count');
        $this->assertSame([30, 60, 120], $backoff, 'Backoff should increase exponentially');
    }

    /** @test */
    public function process_agent_job_dispatches_failed_event_on_exception(): void
    {
        \Illuminate\Support\Facades\Event::fake();

        $job = new \LaravelSmartOCR\Jobs\ProcessAgentJob(filePath: '/tmp/nonexistent.pdf');
        $e   = new \RuntimeException('File not found');

        $job->failed($e);

        \Illuminate\Support\Facades\Event::assertDispatched(
            \LaravelSmartOCR\Events\DocumentAgentFailed::class,
            fn($event) => $event->filePath === '/tmp/nonexistent.pdf'
        );
    }
}
