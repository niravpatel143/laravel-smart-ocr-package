<?php declare(strict_types=1);

namespace LaravelSmartOCR\Training\Classification;

use LaravelSmartOCR\Results\OcrResult;
use LaravelSmartOCR\Services\DocumentClassifier;
use LaravelSmartOCR\Training\Models\ClassificationWeight;

/**
 * Augments the DocumentClassifier with learned term weights.
 *
 * The base classifier scores each document type by counting keyword hits.
 * This class adds a second pass: for the trained agent's document_type,
 * every term that appears in the learned classification weights and is
 * found in the document text contributes its weight to that type's score.
 *
 * Result: documents that use vocabulary consistent with the training
 * examples receive higher confidence for the trained type.
 */
final class TrainedClassifier
{
    /** @param ClassificationWeight[] $weights */
    public function __construct(
        private readonly DocumentClassifier $base,
        private readonly array              $weights,
        private readonly string             $trainedType,
    ) {}

    public function classify(OcrResult $result, array $types = []): array
    {
        $baseResult = $this->base->classify($result, $types);
        $scores     = $baseResult['scores'];

        if (empty($this->weights)) {
            return $baseResult;
        }

        $text = strtolower($result->text());

        // Add weight-boosted hits for the trained document type
        $boost = 0.0;
        foreach ($this->weights as $cw) {
            if (str_contains($text, $cw->term)) {
                $boost += ($cw->weight - 1.0); // extra score above baseline of 1 hit
            }
        }

        if ($boost > 0.0) {
            $scores[$this->trainedType] = ($scores[$this->trainedType] ?? 0) + $boost;

            // Recalculate best type and confidence
            arsort($scores);
            $best  = (string) array_key_first($scores);
            $total = array_sum($scores) ?: 1;
            $conf  = round(min($scores[$best] / max($total, 1), 1.0), 3);

            return [
                'type'       => $best,
                'confidence' => $conf,
                'scores'     => $scores,
            ];
        }

        return $baseResult;
    }
}
