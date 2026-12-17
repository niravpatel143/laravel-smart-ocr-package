<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow;

final class WorkflowResult
{
    /**
     * @param array<string, NodeResult> $nodeReports
     */
    public function __construct(
        public readonly string           $workflowName,
        public readonly string           $status,           // completed|failed|needs_review|partial
        public readonly array            $nodeReports,
        public readonly float            $totalDurationMs,
        private readonly WorkflowContext $context,
        public readonly ?string          $failedAt = null,
        public readonly ?string          $error    = null,
    ) {}

    // ── Data accessors ────────────────────────────────────────────────────

    public function data(string $key, mixed $default = null): mixed
    {
        return $this->context->get($key, $default);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->context->get($key, $default);
    }

    public function context(): WorkflowContext
    {
        return $this->context;
    }

    // ── Status helpers ────────────────────────────────────────────────────

    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function needsReview(): bool
    {
        return $this->status === 'needs_review';
    }

    public function nodeResult(string $nodeId): ?NodeResult
    {
        return $this->nodeReports[$nodeId] ?? null;
    }

    public function toArray(): array
    {
        return [
            'workflow_name'     => $this->workflowName,
            'status'            => $this->status,
            'total_duration_ms' => $this->totalDurationMs,
            'failed_at'         => $this->failedAt,
            'error'             => $this->error,
            'context'           => $this->context->toArray(),
            'node_reports'      => array_map(
                fn(NodeResult $r) => $r->toArray(),
                $this->nodeReports,
            ),
        ];
    }
}
