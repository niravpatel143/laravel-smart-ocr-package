<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Events;

class WorkflowFailed
{
    public function __construct(
        public readonly string $workflowName,
        public readonly string $error,
        public readonly string $executionId,
    ) {}
}
