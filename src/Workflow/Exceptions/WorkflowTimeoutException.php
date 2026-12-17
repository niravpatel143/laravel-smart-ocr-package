<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Exceptions;

class WorkflowTimeoutException extends WorkflowException
{
    public function __construct(int $maxSteps)
    {
        parent::__construct("Workflow exceeded maximum step limit of {$maxSteps}.");
    }
}
