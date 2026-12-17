<?php declare(strict_types=1);

namespace LaravelSmartOCR\Events;

final class DocumentExtractionCompleted
{
    public function __construct(
        public readonly string $documentType,
        public readonly array  $extractedData,
    ) {}
}
