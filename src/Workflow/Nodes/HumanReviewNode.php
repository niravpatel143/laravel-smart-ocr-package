<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use LaravelSmartOCR\Agent\AgentResult;
use LaravelSmartOCR\Models\AgentReview;
use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class HumanReviewNode implements WorkflowNode
{
    public function __construct(private readonly array $config = []) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        $flagOn = $this->config['flag_on'] ?? 'needs_review';

        // Determine whether to create a review record
        $shouldFlag = match ($flagOn) {
            'always'       => true,
            'needs_review' => $this->contextNeedsReview($context),
            'failed'       => $this->contextFailed($context),
            'any'          => $this->contextNeedsReview($context) || $this->contextFailed($context),
            default        => $this->contextNeedsReview($context),
        };

        if (! $shouldFlag) {
            return NodeResult::skipped('review');
        }

        // Build a minimal AgentResult-compatible array from context to pass to AgentReview
        $filePath     = $context->get('input.file_path', '');
        $agentResult  = $context->getObject('agent_result');
        $reviewerNotes = $this->config['reviewer_notes'] ?? '';

        $review = null;

        if ($agentResult instanceof AgentResult) {
            $review = AgentReview::tryCreate(
                result:    $agentResult,
                filePath:  $filePath,
                reason:    $reviewerNotes,
                flaggedBy: 'workflow',
                ocrText:   $context->get('ocr.text'),
            );
        } else {
            // Build a synthetic AgentResult for the review record
            $syntheticResult = $this->buildSyntheticResult($context);
            if ($syntheticResult !== null) {
                $review = AgentReview::tryCreate(
                    result:    $syntheticResult,
                    filePath:  $filePath,
                    reason:    $reviewerNotes,
                    flaggedBy: 'workflow',
                    ocrText:   $context->get('ocr.text'),
                );
            }
        }

        $output = [
            'review' => [
                'id'     => $review?->id,
                'status' => 'pending',
            ],
        ];

        return NodeResult::needsReview('review', $output);
    }

    private function contextNeedsReview(WorkflowContext $context): bool
    {
        $agentStatus      = $context->get('agent_result.status');
        $validationPassed = $context->get('validation.passed');

        return $agentStatus === 'needs_review'
            || $agentStatus === 'partially_completed'
            || $validationPassed === false;
    }

    private function contextFailed(WorkflowContext $context): bool
    {
        return $context->get('agent_result.status') === 'failed';
    }

    private function buildSyntheticResult(WorkflowContext $context): ?AgentResult
    {
        // We need an AgentResult object — build a minimal one from context data
        // Since AgentResult requires ExecutionReport, we import what we need
        try {
            $report = new \LaravelSmartOCR\Agent\Reports\ExecutionReport(
                steps:            [],
                durationMs:       0.0,
                driver:           'unknown',
                classification:   $context->get('classification.type', 'unknown'),
                validationStatus: 'skipped',
                warnings:         [],
                errors:           [],
            );

            return new AgentResult(
                documentType:     $context->get('agent_result.document_type', 'unknown'),
                status:           $context->get('agent_result.status', 'needs_review'),
                data:             $context->get('agent_result.data', []) ?? [],
                issues:           [],
                suggestedActions: [],
                executionReport:  $report,
            );
        } catch (\Throwable) {
            return null;
        }
    }
}
