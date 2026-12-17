<?php declare(strict_types=1);

namespace LaravelSmartOCR\Events;

use LaravelSmartOCR\Agent\AgentResult;
use LaravelSmartOCR\Models\AgentReview;

final class AgentReviewFlagged
{
    public function __construct(
        public readonly AgentReview $review,
        public readonly AgentResult $result,
    ) {}
}
