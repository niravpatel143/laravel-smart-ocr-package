<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent;

use LaravelSmartOCR\Agent\Reports\ExecutionReport;
use LaravelSmartOCR\Agent\Validation\ValidationIssue;

final class AgentResult
{
    /**
     * @param ValidationIssue[] $issues
     */
    public function __construct(
        public readonly string          $documentType,
        public readonly string          $status,          // completed|needs_review|partially_completed|failed|duplicate
        public readonly array           $data,
        public readonly array           $issues,
        public readonly array           $suggestedActions,
        public readonly ExecutionReport $executionReport,
        public readonly array           $confidence = [], // field => confidence|null
        public readonly ?string         $ocrText    = null,
    ) {}

    public function isSuccessful(): bool
    {
        return in_array($this->status, ['completed', 'partially_completed'], true);
    }

    public function needsReview(): bool
    {
        return $this->status === 'needs_review';
    }

    public function hasIssues(): bool
    {
        return count($this->issues) > 0;
    }

    public function isDuplicate(): bool
    {
        return $this->status === 'duplicate';
    }

    /**
     * Persist this result to the agent review queue immediately.
     * Returns the created AgentReview or null if the table does not exist.
     */
    public function flag(string $filePath = '', string $reason = '', string $flaggedBy = 'developer'): ?\LaravelSmartOCR\Models\AgentReview
    {
        return \LaravelSmartOCR\Models\AgentReview::tryCreate($this, $filePath, $reason, $flaggedBy);
    }

    public function toArray(): array
    {
        return [
            'success'           => $this->isSuccessful(),
            'document_type'     => $this->documentType,
            'status'            => $this->status,
            'data'              => $this->data,
            'issues'            => array_map(fn(ValidationIssue $i) => $i->toArray(), $this->issues),
            'suggested_actions' => $this->suggestedActions,
            'execution_report'  => $this->executionReport->toArray(),
            'confidence'        => $this->confidence,
        ];
    }
}
