<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class ConditionNode implements WorkflowNode
{
    public function __construct(
        private readonly string $nodeId,
        private readonly array  $config = [],
    ) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        $branches = $this->config['branches'] ?? [];

        foreach ($branches as $branch) {
            $condition = $branch['condition'] ?? null;
            $next      = $branch['next'] ?? null;

            if ($condition === null || $next === null) {
                continue;
            }

            // Stored as ['callable'] marker — cannot evaluate without the closure
            if ($condition === ['callable']) {
                continue;
            }

            if (is_callable($condition) && $condition($context)) {
                return NodeResult::branched($this->nodeId, $next);
            }
        }

        // No branch matched — fall through to default next
        return NodeResult::completed($this->nodeId);
    }
}
