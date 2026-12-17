<?php declare(strict_types=1);

namespace LaravelSmartOCR\Training\Evaluation;

use LaravelSmartOCR\Extraction\Engines\RulesEngine;
use LaravelSmartOCR\Results\OcrResult;
use LaravelSmartOCR\Training\Extraction\TrainedRulesEngine;
use LaravelSmartOCR\Training\Models\TrainedAgent;

/**
 * Measures field-level extraction accuracy for a trained agent.
 *
 * Returns an EvaluationReport that contains:
 *  - per-field accuracy with and without learned patterns
 *  - overall (average) accuracy
 *  - per-field improvement delta
 *
 * ⚠ DATA LEAKAGE WARNING
 * When called without an explicit $examples argument, evaluate() uses the
 * agent's stored training examples — the same data the patterns were learned
 * from. This inflates accuracy scores and masks overfitting.
 *
 * For honest accuracy numbers, use evaluateHoldout() with examples that were
 * NOT part of the training set, or pass a held-out subset via $examples.
 */
final class ExtractionEvaluator
{
    /**
     * Evaluate on a separate holdout set that was never used during training.
     *
     * @param array<int, array{ocr_text: string, ground_truth: array<string,mixed>}> $holdoutExamples
     */
    public function evaluateHoldout(TrainedAgent $agent, array $holdoutExamples): EvaluationReport
    {
        return $this->evaluate($agent, $holdoutExamples);
    }

    public function evaluate(
        TrainedAgent $agent,
        ?array       $examples        = null,
        bool         $compareBaseline = true,
    ): EvaluationReport {
        $rows = $examples ?? $agent->trainingExamples->toArray();

        if (empty($rows)) {
            throw new \RuntimeException(
                "Agent '{$agent->name}' has no training examples to evaluate against."
            );
        }

        $schema        = $this->buildSchema($agent);
        $baseEngine    = new RulesEngine();
        $trainedEngine = $this->buildTrainedEngine($agent);

        $fieldTrained  = [];
        $fieldBaseline = [];

        foreach ($rows as $row) {
            $text        = $row['ocr_text'] ?? '';
            $groundTruth = is_array($row['ground_truth']) ? $row['ground_truth'] : (json_decode($row['ground_truth'] ?? '{}', true) ?? []);

            if ($text === '' || empty($groundTruth)) continue;

            $ocrResult        = OcrResult::fromArray(['text' => $text, 'provider' => 'training']);
            $trainedExtracted = $trainedEngine->extract($ocrResult, ['properties' => $schema]);
            $baseExtracted    = $compareBaseline ? $baseEngine->extract($ocrResult, ['properties' => $schema]) : [];

            foreach ($groundTruth as $field => $expected) {
                $empty = ['tp' => 0, 'fp' => 0, 'fn' => 0, 'tn' => 0, 'correct' => 0, 'total' => 0];
                $fieldTrained[$field]  = $fieldTrained[$field]  ?? $empty;
                $fieldBaseline[$field] = $fieldBaseline[$field] ?? $empty;

                $fieldTrained[$field]['total']++;
                $fieldBaseline[$field]['total']++;

                $expectedStr = (string) $expected;
                $trainedStr  = (string) ($trainedExtracted[$field] ?? '');
                $baseStr     = $compareBaseline ? (string) ($baseExtracted[$field] ?? '') : '';

                // Trained engine metrics
                $trainedMatch = $this->valuesMatch($trainedStr, $expectedStr);
                if ($trainedMatch) {
                    $fieldTrained[$field]['correct']++;
                    $fieldTrained[$field]['tp']++;
                } elseif ($trainedStr !== '' && $expectedStr !== '') {
                    $fieldTrained[$field]['fp']++;
                    $fieldTrained[$field]['fn']++;
                } elseif ($trainedStr === '' && $expectedStr !== '') {
                    $fieldTrained[$field]['fn']++;
                } elseif ($trainedStr !== '' && $expectedStr === '') {
                    $fieldTrained[$field]['fp']++;
                } else {
                    $fieldTrained[$field]['tn']++;
                    $fieldTrained[$field]['correct']++;
                }

                if ($compareBaseline) {
                    $baseMatch = $this->valuesMatch($baseStr, $expectedStr);
                    if ($baseMatch) {
                        $fieldBaseline[$field]['correct']++;
                        $fieldBaseline[$field]['tp']++;
                    } elseif ($baseStr !== '' && $expectedStr !== '') {
                        $fieldBaseline[$field]['fp']++;
                        $fieldBaseline[$field]['fn']++;
                    } elseif ($baseStr === '' && $expectedStr !== '') {
                        $fieldBaseline[$field]['fn']++;
                    } elseif ($baseStr !== '' && $expectedStr === '') {
                        $fieldBaseline[$field]['fp']++;
                    } else {
                        $fieldBaseline[$field]['tn']++;
                        $fieldBaseline[$field]['correct']++;
                    }
                }
            }
        }

        // Build reports
        $fieldReports   = $this->buildFieldReport($fieldTrained);
        $baselineReport = $compareBaseline ? $this->buildFieldReport($fieldBaseline) : null;

        $overallAccuracy = count($fieldReports) > 0
            ? array_sum(array_column($fieldReports, 'accuracy')) / count($fieldReports)
            : 0.0;

        return new EvaluationReport(
            agentName:       $agent->name,
            documentType:    $agent->document_type,
            version:         $agent->version,
            fieldReports:    $fieldReports,
            overallAccuracy: round($overallAccuracy, 4),
            baselineReport:  $baselineReport,
        );
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function buildSchema(TrainedAgent $agent): array
    {
        $schema = [];
        foreach ($agent->field_definitions ?? [] as $f) {
            if (empty($f['name'])) continue;
            $schema[$f['name']] = [
                'type'        => $f['type']        ?? 'string',
                'description' => $f['description'] ?? $f['name'],
            ];
        }
        return $schema;
    }

    private function buildTrainedEngine(TrainedAgent $agent): TrainedRulesEngine
    {
        $patterns = $agent->learnedPatterns()
            ->where('is_active', true)
            ->orderByDesc('precision_score')
            ->get()
            ->all();

        return new TrainedRulesEngine(new RulesEngine(), $patterns);
    }

    private function buildFieldReport(array $fieldCounts): array
    {
        $report = [];
        foreach ($fieldCounts as $field => $counts) {
            $tp  = $counts['tp'] ?? 0;
            $fp  = $counts['fp'] ?? 0;
            $fn  = $counts['fn'] ?? 0;
            $tn  = $counts['tn'] ?? 0;

            $accuracy  = $counts['total'] > 0 ? $counts['correct'] / $counts['total'] : 0.0;
            $precision = ($tp + $fp) > 0 ? $tp / ($tp + $fp) : 0.0;
            $recall    = ($tp + $fn) > 0 ? $tp / ($tp + $fn) : 0.0;
            $fpr       = ($fp + $tn) > 0 ? $fp / ($fp + $tn) : 0.0;

            $report[$field] = [
                'accuracy'  => round($accuracy, 4),
                'precision' => round($precision, 4),
                'recall'    => round($recall, 4),
                'fpr'       => round($fpr, 4),
                'correct'   => $counts['correct'],
                'total'     => $counts['total'],
                'tp'        => $tp,
                'fp'        => $fp,
                'fn'        => $fn,
                'tn'        => $tn,
            ];
        }
        return $report;
    }

    public function valuesMatch(string $extracted, string $expected): bool
    {
        if ($expected === '') return $extracted === '';

        $normalize = static fn($v) => strtolower(trim(preg_replace('/[\s,\$€£₹¥]+/u', '', $v) ?? $v));
        $n1 = $normalize($extracted);
        $n2 = $normalize($expected);

        return $n1 !== '' && $n2 !== '' && ($n1 === $n2 || str_contains($n1, $n2) || str_contains($n2, $n1));
    }
}
