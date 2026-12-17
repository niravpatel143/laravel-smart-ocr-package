<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class InputNode implements WorkflowNode
{
    public function __construct(private readonly array $config = []) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        $filePath = $context->get('input.file_path');

        if ($filePath === null || $filePath === '') {
            return NodeResult::failed('input', 'No file_path set in context. Use WorkflowContext::withFile().');
        }

        if (($this->config['validate_exists'] ?? false) && ! file_exists($filePath)) {
            return NodeResult::failed('input', "File does not exist: {$filePath}");
        }

        return NodeResult::completed('input', ['input' => ['validated' => true]]);
    }
}
