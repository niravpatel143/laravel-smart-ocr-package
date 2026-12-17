<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Validation;

final class ValidationIssue
{
    public const SEVERITY_ERROR   = 'error';
    public const SEVERITY_WARNING = 'warning';
    public const SEVERITY_INFO    = 'info';

    public const TYPE_MISSING      = 'missing';
    public const TYPE_INVALID      = 'invalid';
    public const TYPE_INCONSISTENT = 'inconsistent';
    public const TYPE_UNVERIFIED   = 'unverified';

    public function __construct(
        public readonly string $field,
        public readonly string $message,
        public readonly string $severity = self::SEVERITY_ERROR,
        public readonly string $type     = self::TYPE_INVALID,
    ) {}

    public function toArray(): array
    {
        return [
            'field'    => $this->field,
            'message'  => $this->message,
            'severity' => $this->severity,
            'type'     => $this->type,
        ];
    }
}
