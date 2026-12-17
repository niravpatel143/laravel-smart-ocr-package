<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Events;

use LaravelSmartOCR\Workflow\WorkflowResult;

class WorkflowCompleted
{
    public function __construct(
        public readonly string         $workflowName,
        public readonly WorkflowResult $result,
        public readonly string         $executionId,
    ) {}
}
