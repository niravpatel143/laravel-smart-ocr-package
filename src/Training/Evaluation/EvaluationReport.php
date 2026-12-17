<?php declare(strict_types=1);

namespace LaravelSmartOCR\Training\Evaluation;

/**
 * Immutable result of evaluating a trained agent against its training examples.
 *
 * fieldReports schema:
 *   ['field_name' => ['accuracy' => 0.9, 'correct' => 9, 'total' => 10]]
 *
 * baselineReport has the same schema but records results obtained without
 * learned patterns, enabling direct before/after comparison.
 */
final class EvaluationReport
{
    public function __construct(
        public readonly string  $agentName,
        public readonly string  $documentType,
        public readonly int     $version,
        public readonly array   $fieldReports,
        public readonly float   $overallAccuracy,
        public readonly ?array  $baselineReport = null,
    ) {}

    public function accuracy(string $field): float
    {
        return (float) ($this->fieldReports[$field]['accuracy'] ?? 0.0);
    }

    public function baselineAccuracy(string $field): float
    {
        return (float) ($this->baselineReport[$field]['accuracy'] ?? 0.0);
    }

    public function improvement(string $field): float
    {
        return $this->accuracy($field) - $this->baselineAccuracy($field);
    }

    public function baselineOverallAccuracy(): float
    {
        if ($this->baselineReport === null || empty($this->baselineReport)) return 0.0;
        return array_sum(array_column($this->baselineReport, 'accuracy')) / count($this->baselineReport);
    }

    public function overallImprovement(): float
    {
        return $this->overallAccuracy - $this->baselineOverallAccuracy();
    }

    public function improvedFields(): array
    {
        return array_keys(array_filter(
            $this->fieldReports,
            fn($_, $field) => $this->improvement($field) > 0.0,
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    public function toArray(): array
    {
        $fields = [];
        foreach ($this->fieldReports as $field => $stats) {
            $fields[$field] = array_merge($stats, [
                'baseline_accuracy' => $this->baselineAccuracy($field),
                'improvement'       => round($this->improvement($field), 4),
            ]);
        }

        return [
            'agent_name'               => $this->agentName,
            'document_type'            => $this->documentType,
            'version'                  => $this->version,
            'overall_accuracy'         => round($this->overallAccuracy, 4),
            'baseline_overall_accuracy'=> round($this->baselineOverallAccuracy(), 4),
            'overall_improvement'      => round($this->overallImprovement(), 4),
            'fields'                   => $fields,
        ];
    }
}
