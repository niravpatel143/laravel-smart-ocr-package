<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Duplicate;

final class DuplicateResult
{
    public function __construct(
        public readonly bool    $isDuplicate,
        public readonly ?string $matchType,
        public readonly ?string $matchedId,
        public readonly array   $fingerprint,
    ) {}
}
