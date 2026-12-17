<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class EventNode implements WorkflowNode
{
    public function __construct(
        private readonly string $nodeId,
        private readonly array  $config = [],
    ) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        $eventClass  = $this->config['event_class'] ?? null;
        $payloadKeys = $this->config['payload_keys'] ?? [];

        if ($eventClass === null || ! class_exists($eventClass)) {
            return NodeResult::failed($this->nodeId, "Event class not found: {$eventClass}");
        }

        $payload = [];
        foreach ($payloadKeys as $key) {
            $payload[$key] = $context->get($key);
        }

        try {
            $event = empty($payload)
                ? new $eventClass()
                : new $eventClass(...array_values($payload));

            event($event);
        } catch (\Throwable $e) {
            return NodeResult::failed($this->nodeId, 'Failed to dispatch event: ' . $e->getMessage());
        }

        return NodeResult::completed($this->nodeId);
    }
}
