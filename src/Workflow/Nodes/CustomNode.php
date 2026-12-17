<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use Illuminate\Contracts\Container\Container;
use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class CustomNode implements WorkflowNode
{
    public function __construct(
        private readonly string    $nodeId,
        private readonly Container $container,
        private readonly array     $config = [],
    ) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        $handler = $this->config['handler'] ?? null;

        if ($handler === null) {
            return NodeResult::failed($this->nodeId, 'No handler configured for CustomNode.');
        }

        // Closure handler
        if ($handler instanceof \Closure) {
            $result = $handler($context);
            return $this->normalizeResult($result);
        }

        // String class name
        if (is_string($handler)) {
            if (! class_exists($handler)) {
                return NodeResult::failed($this->nodeId, "Custom handler class not found: {$handler}");
            }

            $instance = $this->container->make($handler);

            if ($instance instanceof WorkflowNode) {
                return $instance->execute($context);
            }

            if (is_callable($instance)) {
                $result = $instance($context);
                return $this->normalizeResult($result);
            }

            return NodeResult::failed($this->nodeId, "Handler {$handler} must implement WorkflowNode or be callable.");
        }

        return NodeResult::failed($this->nodeId, 'Handler must be a Closure or class name string.');
    }

    private function normalizeResult(mixed $result): NodeResult
    {
        if ($result instanceof NodeResult) {
            return $result;
        }

        return NodeResult::completed($this->nodeId, is_array($result) ? $result : []);
    }
}
