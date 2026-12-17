<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class TransformNode implements WorkflowNode
{
    public function __construct(
        private readonly string   $nodeId,
        private readonly \Closure $fn,
        private readonly array    $config = [],
    ) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        $inputKey  = $this->config['input_key'] ?? null;
        $outputKey = $this->config['output_key'] ?? null;

        $input = $inputKey !== null ? $context->get($inputKey) : $context->all();

        $result = ($this->fn)($input, $context);

        $output = [];
        if ($outputKey !== null && $result !== null) {
            $this->setNested($output, $outputKey, $result);
        } elseif (is_array($result)) {
            $output = $result;
        }

        return NodeResult::completed($this->nodeId, $output);
    }

    private function setNested(array &$array, string $key, mixed $value): void
    {
        $keys = explode('.', $key);
        $ref  = &$array;
        foreach ($keys as $k) {
            if (! isset($ref[$k]) || ! is_array($ref[$k])) {
                $ref[$k] = [];
            }
            $ref = &$ref[$k];
        }
        $ref = $value;
    }
}
