<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Events;

class WorkflowStarted
{
    public function __construct(
        public readonly string $workflowName,
        public readonly string $filePath,
        public readonly string $executionId,
    ) {}
}
