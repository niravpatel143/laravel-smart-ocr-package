<?php declare(strict_types=1);

namespace LaravelSmartOCR\Training\Extraction;

use LaravelSmartOCR\Extraction\Engines\RulesEngine;
use LaravelSmartOCR\Results\OcrResult;
use LaravelSmartOCR\Training\Models\LearnedPattern;

/**
 * Augments the default RulesEngine with learned patterns persisted in the
 * learned_patterns table.
 *
 * Strategy:
 *   1. Run the standard RulesEngine for all fields.
 *   2. For every field that has active learned patterns:
 *      - If the field is null or the best learned pattern has precision ≥ 0.8,
 *        try applying learned patterns in descending precision order.
 *      - The first matching learned pattern wins (overrides the default result).
 *   3. Return the merged data.
 *
 * This guarantees backward compatibility: if no learned patterns exist the
 * output is identical to the default RulesEngine.
 */
final class TrainedRulesEngine
{
    /** Minimum precision for a learned pattern to override a non-null default value. */
    private const OVERRIDE_THRESHOLD = 0.80;

    /** @param LearnedPattern[] $patterns */
    public function __construct(
        private readonly RulesEngine $baseEngine,
        private readonly array       $patterns,
    ) {}

    public function extract(OcrResult $result, array $schema): array
    {
        return $this->extractWithConfidence($result, $schema)['data'];
    }

    /**
     * Extract fields and return both values and per-field confidence scores.
     *
     * @return array{data: array<string,mixed>, confidence: array<string,float|null>}
     */
    public function extractWithConfidence(OcrResult $result, array $schema): array
    {
        $data       = $this->baseEngine->extract($result, $schema);
        $text       = $result->text();
        $confidence = [];

        // Group patterns by field for efficient lookup
        $byField = [];
        foreach ($this->patterns as $pattern) {
            if ($pattern->is_active) {
                $byField[$pattern->field_name][] = $pattern;
            }
        }

        foreach ($byField as $field => $fieldPatterns) {
            // Sort by precision descending (already done by query, but ensure it)
            usort($fieldPatterns, fn($a, $b) => $b->precision_score <=> $a->precision_score);

            $currentValue = $data[$field] ?? null;

            foreach ($fieldPatterns as $lp) {
                // Only allow override when: value is null OR pattern has very high precision
                if ($currentValue !== null && $lp->precision_score < self::OVERRIDE_THRESHOLD) {
                    continue;
                }

                if (@preg_match($lp->pattern, $text, $m)) {
                    $extracted = rtrim(trim($m[1]), " \t.,;:\$€£₹¥");
                    if ($extracted !== '') {
                        $type = $schema['properties'][$field]['type'] ?? 'string';
                        $data[$field]       = $this->cast($extracted, $type);
                        $confidence[$field] = (float) $lp->precision_score;
                        break;
                    }
                }
            }
        }

        return ['data' => $data, 'confidence' => $confidence];
    }

    private function cast(string $v, string $type): mixed
    {
        $v = trim($v, " \t\n\r\0\x0B\$€£¥₹,"); // currency chars are literal — no interpolation risk
        return match ($type) {
            'number'  => is_numeric(str_replace(',', '', $v)) ? (float) str_replace(',', '', $v) : null,
            'integer' => is_numeric($v) ? (int) $v : null,
            'boolean' => in_array(strtolower($v), ['yes', 'true', '1'], true),
            default   => $v ?: null,
        };
    }
}
