<?php declare(strict_types=1);

namespace LaravelSmartOCR\Training\Profiles;

use LaravelSmartOCR\Agent\Profiles\DocumentProfile;
use LaravelSmartOCR\Training\Models\TrainedAgent;

/**
 * A dynamic DocumentProfile built from a TrainedAgent's field_definitions
 * config.  This allows the trained agent to supply its own extraction schema
 * and required-field list to the existing AgentExecutor / AgentValidator
 * pipeline without any changes to those classes.
 */
final class TrainedDocumentProfile implements DocumentProfile
{
    public function __construct(private readonly TrainedAgent $agent) {}

    public function type(): string
    {
        return $this->agent->document_type;
    }

    public function extractionSchema(): array
    {
        $schema = [];
        foreach ($this->agent->field_definitions ?? [] as $field) {
            $name  = $field['name'] ?? '';
            if ($name === '') continue;

            $schema[$name] = [
                'type'        => $field['type']        ?? 'string',
                'description' => $field['description'] ?? $name,
            ];

            // If the field has aliases, embed them in the description so the
            // default RulesEngine keyword splitter picks them up as well.
            if (!empty($field['aliases'])) {
                $aliasStr           = implode(' ', $field['aliases']);
                $schema[$name]['description'] .= ' ' . $aliasStr;
            }
        }
        return $schema;
    }

    public function requiredFields(): array
    {
        return collect($this->agent->field_definitions ?? [])
            ->filter(fn($f) => (bool) ($f['required'] ?? false))
            ->pluck('name')
            ->all();
    }

    /** Cross-field checks are defined via validation_config, not here. */
    public function crossFieldChecks(): array
    {
        return [];
    }

    public function failureSuggestions(): array
    {
        return [
            "Review extracted fields against the original document.",
            "Consider adding more training examples for edge cases.",
        ];
    }
}
