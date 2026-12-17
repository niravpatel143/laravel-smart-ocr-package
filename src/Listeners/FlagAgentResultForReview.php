<?php declare(strict_types=1);

namespace LaravelSmartOCR\Listeners;

use LaravelSmartOCR\Events\DocumentAgentCompleted;
use LaravelSmartOCR\Models\AgentReview;

final class FlagAgentResultForReview
{
    public function handle(DocumentAgentCompleted $event): void
    {
        if (! config('smart-ocr.agent.review.auto_flag', true)) {
            return;
        }

        $result = $event->result;

        if (! in_array($result->status, ['needs_review', 'failed', 'partially_completed'], true)) {
            return;
        }

        AgentReview::tryCreate($result);
    }
}
