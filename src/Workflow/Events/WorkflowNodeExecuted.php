<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Events;

use LaravelSmartOCR\Workflow\NodeResult;

class WorkflowNodeExecuted
{
    public function __construct(
        public readonly string     $workflowName,
        public readonly string     $nodeId,
        public readonly NodeResult $result,
    ) {}
}
