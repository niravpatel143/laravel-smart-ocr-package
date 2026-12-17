<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class PatternMatcherNode implements WorkflowNode
{
    public function __construct(private readonly array $config = []) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        $textKey  = $this->config['text_key'] ?? 'ocr.text';
        $patterns = $this->config['patterns'] ?? [];

        $text = $context->get($textKey, '');

        if (! is_string($text)) {
            $text = '';
        }

        $matches = [];
        foreach ($patterns as $field => $pattern) {
            if (preg_match($pattern, $text, $m)) {
                $matches["pattern_match.{$field}"] = $m[1] ?? $m[0];
            } else {
                $matches["pattern_match.{$field}"] = null;
            }
        }

        // Build nested output
        $output = [];
        foreach ($matches as $dotKey => $value) {
            $this->setNested($output, $dotKey, $value);
        }

        return NodeResult::completed('patterns', $output);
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
