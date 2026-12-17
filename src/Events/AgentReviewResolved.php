<?php declare(strict_types=1);

namespace LaravelSmartOCR\Events;

use LaravelSmartOCR\Models\AgentReview;

final class AgentReviewResolved
{
    public function __construct(
        public readonly AgentReview $review,
    ) {}
}
