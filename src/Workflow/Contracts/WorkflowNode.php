<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Contracts;

use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

interface WorkflowNode
{
    public function execute(WorkflowContext $context): NodeResult;
}
