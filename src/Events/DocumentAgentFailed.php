<?php declare(strict_types=1);

namespace LaravelSmartOCR\Events;

final class DocumentAgentFailed
{
    public function __construct(
        public readonly string     $filePath,
        public readonly \Throwable $exception,
    ) {}
}
