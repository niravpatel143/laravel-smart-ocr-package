<?php declare(strict_types=1);

namespace LaravelSmartOCR\Events;

final class DocumentAgentNeedsReview
{
    public function __construct(
        public readonly string $documentType,
        public readonly array  $reasons,
    ) {}
}
