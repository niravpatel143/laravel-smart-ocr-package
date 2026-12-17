<?php declare(strict_types=1);

namespace LaravelSmartOCR\Events;

use LaravelSmartOCR\Agent\Validation\ValidationIssue;

final class DocumentValidationCompleted
{
    /** @param ValidationIssue[] $issues */
    public function __construct(
        public readonly string $documentType,
        public readonly array  $issues,
        public readonly bool   $passed,
    ) {}
}
