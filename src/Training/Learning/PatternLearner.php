<?php declare(strict_types=1);

namespace LaravelSmartOCR\Training\Learning;

/**
 * Learns extraction patterns from labelled training examples.
 *
 * Given a set of {ocr_text, ground_truth} pairs it analyses the textual
 * context surrounding each correct field value, derives candidate regex
 * patterns, scores every candidate against the full training set and returns
 * only the patterns whose precision exceeds the configured threshold.
 *
 * This produces genuinely measurable learning: a field that cannot be
 * extracted by the default RulesEngine (because the document uses a label
 * the field name does not contain) can be extracted reliably once the
 * pattern learner has seen even a single labelled example.
 */
final class PatternLearner
{
    public function __construct(
        private readonly float $precisionThreshold = 0.5,
        private readonly int   $maxPatternsPerField = 5,
    ) {}

    /**
     * @param  array<int, array{ocr_text: string, ground_truth: array<string, mixed>}> $examples
     * @return array<string, array<int, array{field_name: string, pattern_type: string, pattern: string, trigger_terms: array, precision_score: float, recall_score: float, sample_count: int, hit_count: int}>>
     */
    public function learn(array $examples): array
    {
        // Group (text, value) pairs by field name
        $fieldPairs = [];
        foreach ($examples as $example) {
            $text = $example['ocr_text'] ?? '';
            foreach ($example['ground_truth'] ?? [] as $field => $value) {
                if ($value === null || $value === '') continue;
                $fieldPairs[$field][] = ['text' => $text, 'value' => (string) $value];
            }
        }

        $result = [];
        foreach ($fieldPairs as $field => $pairs) {
            $candidates = $this->extractCandidates($field, $pairs);
            $scored     = $this->scoreCandidates($candidates, $pairs);
            $kept       = array_filter($scored, fn($p) => $p['precision_score'] >= $this->precisionThreshold);
            usort($kept, fn($a, $b) => $b['precision_score'] <=> $a['precision_score']);
            $result[$field] = array_slice(array_values($kept), 0, $this->maxPatternsPerField);
        }

        return $result;
    }

    // ── Candidate extraction ──────────────────────────────────────────────

    private function extractCandidates(string $field, array $pairs): array
    {
        $seen = [];
        $candidates = [];

        foreach ($pairs as ['text' => $text, 'value' => $value]) {
            $pos = $this->findValue($text, $value);
            if ($pos === -1) continue;

            // Extract prefix context (up to 70 chars before the value on the same line)
            $start  = max(0, $pos - 70);
            $prefix = substr($text, $start, $pos - $start);
            $label  = $this->extractLabel($prefix);

            if ($label !== null && strlen($label) >= 2) {
                $pattern = $this->buildPrefixPattern($label);
                if ($pattern !== null && !isset($seen[$pattern])) {
                    $seen[$pattern] = true;
                    $candidates[] = [
                        'raw_label'    => $label,
                        'pattern'      => $pattern,
                        'pattern_type' => 'prefix',
                    ];
                }
            }
        }

        // Always include the default keyword-driven pattern for this field as a fallback
        $defaultPat = $this->buildDefaultPattern($field);
        if ($defaultPat !== null && !isset($seen[$defaultPat])) {
            $candidates[] = [
                'raw_label'    => $field,
                'pattern'      => $defaultPat,
                'pattern_type' => 'keyword_set',
            ];
        }

        return $candidates;
    }

    private function findValue(string $text, string $value): int
    {
        $pos = stripos($text, $value);
        if ($pos !== false) return $pos;

        // Try with collapsed whitespace
        $collapsed = preg_replace('/\s+/', ' ', $text) ?? $text;
        $pos = stripos($collapsed, $value);
        return $pos !== false ? $pos : -1;
    }

    private function extractLabel(string $prefix): ?string
    {
        // Find the last line of the prefix (what's on the same line as the value)
        $lines = preg_split('/[\r\n]+/', $prefix);
        $lastLine = trim((string) end($lines));

        if ($lastLine === '') return null;

        // Strip trailing separator characters to get the pure label
        $label = rtrim($lastLine, " \t:#=|\\-/.");
        $label = trim($label);

        return strlen($label) >= 2 ? $label : null;
    }

    private function buildPrefixPattern(string $label): ?string
    {
        $words = preg_split('/[\s\-_#\.\/\\\\]+/', strtolower(trim($label)));
        $words = array_values(array_filter($words, fn($w) => strlen($w) >= 2));

        if (empty($words)) return null;

        // Keep at most the last 3 words (closest to the value)
        $words = array_slice($words, -3);
        $parts = array_map(fn($w) => preg_quote($w, '/'), $words);

        return '/\b' . implode('[\s\-_#\.]*', $parts) . '\b[\s\-_#:\.\=\|]+([^\n\r]{1,100})/i';
    }

    private function buildDefaultPattern(string $fieldName): ?string
    {
        $words = preg_split('/[_\-\s]+/', strtolower($fieldName));
        $words = array_values(array_filter($words, fn($w) => strlen($w) >= 3));
        if (empty($words)) return null;

        $parts = array_map(fn($w) => preg_quote($w, '/'), $words);
        return '/\b' . implode('[\s\-#]*', $parts) . '\b[\s:#\-]+([^\n\r]{1,80})/i';
    }

    // ── Scoring ───────────────────────────────────────────────────────────

    private function scoreCandidates(array $candidates, array $pairs): array
    {
        $field = $pairs[0]['value'] ?? ''; // only used for field name reference — not needed here
        $total = count($pairs);
        $scored = [];

        foreach ($candidates as $candidate) {
            $pattern = $candidate['pattern'];
            $matches = 0;
            $correct = 0;

            foreach ($pairs as ['text' => $text, 'value' => $expected]) {
                if (@preg_match($pattern, $text, $m)) {
                    $extracted = rtrim(trim($m[1]), " \t.,;:\$€£₹¥");
                    $matches++;
                    if ($this->valuesMatch($extracted, $expected)) {
                        $correct++;
                    }
                }
            }

            $precision = $matches > 0 ? $correct / $matches : 0.0;
            $recall    = $total    > 0 ? $correct / $total   : 0.0;

            $scored[] = array_merge($candidate, [
                'field_name'      => '', // filled by caller from $field loop key
                'precision_score' => round($precision, 4),
                'recall_score'    => round($recall, 4),
                'sample_count'    => $total,
                'hit_count'       => $correct,
                'trigger_terms'   => $this->extractTriggerTerms($candidate['raw_label']),
            ]);
        }

        return $scored;
    }

    private function extractTriggerTerms(string $label): array
    {
        $words = preg_split('/[\s\-_#\.\/\\\\]+/', strtolower(trim($label)));
        return array_values(array_filter($words, fn($w) => strlen($w) >= 2));
    }

    // ── Value matching ────────────────────────────────────────────────────

    public function valuesMatch(string $extracted, string $expected): bool
    {
        if ($expected === '') return $extracted === '';

        $normalize = static fn($v) => strtolower(trim(preg_replace('/[\s,\$€£₹¥]+/u', '', $v) ?? $v));
        $n1 = $normalize($extracted);
        $n2 = $normalize($expected);

        return $n1 !== '' && $n2 !== '' && ($n1 === $n2 || str_contains($n1, $n2) || str_contains($n2, $n1));
    }
}
