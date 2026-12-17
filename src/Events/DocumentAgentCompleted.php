<?php declare(strict_types=1);

namespace LaravelSmartOCR\Events;

use LaravelSmartOCR\Agent\AgentResult;

final class DocumentAgentCompleted
{
    public function __construct(
        public readonly AgentResult $result,
    ) {}
}
