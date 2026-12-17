<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class OutputNode implements WorkflowNode
{
    public function __construct(private readonly array $config = []) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        $fields = $this->config['fields'] ?? [];
        $all    = $context->all();

        if (empty($fields)) {
            $data = $all;
        } else {
            $data = [];
            foreach ($fields as $key) {
                $value = $context->get($key);
                if ($value !== null) {
                    $this->setNested($data, $key, $value);
                }
            }
        }

        return NodeResult::completed('output', [
            'output' => [
                'data' => $data,
            ],
        ]);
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
