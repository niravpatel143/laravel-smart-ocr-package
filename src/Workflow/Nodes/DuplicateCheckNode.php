<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use LaravelSmartOCR\Agent\Duplicate\DuplicateDetector;
use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class DuplicateCheckNode implements WorkflowNode
{
    public function __construct(private readonly array $config = []) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        $filePath = $context->get('input.file_path', '');
        $dataKey  = $this->config['data_key'] ?? 'agent_result.data';
        $data     = $context->get($dataKey, []);
        $type     = $context->get('classification.type')
            ?? $context->get('agent_result.document_type', 'unknown');

        try {
            $detector = new DuplicateDetector();
            $result   = $detector->check($filePath, is_array($data) ? $data : [], $type);

            return NodeResult::completed('dup-check', [
                'duplicate' => [
                    'is_duplicate' => $result->isDuplicate,
                    'matched_id'   => $result->matchedId ?? null,
                    'match_type'   => $result->matchType ?? null,
                ],
            ]);
        } catch (\Throwable $e) {
            return NodeResult::failed('dup-check', 'Duplicate check failed: ' . $e->getMessage());
        }
    }
}
