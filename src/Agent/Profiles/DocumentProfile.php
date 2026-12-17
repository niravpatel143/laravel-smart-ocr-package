<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Profiles;

interface DocumentProfile
{
    /** Unique type identifier, e.g. 'invoice'. */
    public function type(): string;

    /**
     * Schema for the RulesEngine: ['fieldName' => 'description'].
     * Values can also be ['type' => 'number', 'description' => '...'].
     */
    public function extractionSchema(): array;

    /**
     * Required field names. Agent will flag missing ones.
     * @return string[]
     */
    public function requiredFields(): array;

    /**
     * Cross-field validation rules specific to this document type.
     * Returns array of ['check' => fn(array $data): ?string] entries.
     * The callable returns null on pass, or an error message string.
     * @return array<string, callable>
     */
    public function crossFieldChecks(): array;

    /**
     * Suggested actions if validation fails.
     * @return string[]
     */
    public function failureSuggestions(): array;
}
