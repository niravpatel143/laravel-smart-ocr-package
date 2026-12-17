<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Exceptions;

class NodeExecutionException extends WorkflowException
{
    public function __construct(string $nodeId, string $message, ?\Throwable $previous = null)
    {
        parent::__construct("Node '{$nodeId}' failed: {$message}", 0, $previous);
    }
}
