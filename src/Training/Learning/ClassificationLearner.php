<?php declare(strict_types=1);

namespace LaravelSmartOCR\Training\Learning;

/**
 * Learns classification term weights from labelled training examples.
 *
 * Uses a document-frequency approach: terms that appear in a high
 * proportion of the training examples for a given document type are
 * promoted with a weight > 1.0.  Those weights are later applied by
 * TrainedClassifier to boost scores when the learnt type matches the
 * agent's configured document_type.
 */
final class ClassificationLearner
{
    private const STOP_WORDS = [
        'the', 'and', 'for', 'are', 'this', 'that', 'with', 'from',
        'has', 'have', 'was', 'were', 'been', 'will', 'may', 'can',
        'not', 'any', 'all', 'its', 'their', 'your', 'our', 'you',
        'page', 'date', 'name', 'number', 'amount',
    ];

    public function __construct(
        private readonly float $minDocumentFrequency = 0.5,
        private readonly int   $maxTerms             = 50,
    ) {}

    /**
     * @param  array<int, array{ocr_text: string}> $examples
     * @return array<string, array{weight: float, count: int}>  term → {weight, count}
     */
    public function learn(array $examples, string $documentType): array
    {
        $totalExamples = count($examples);
        if ($totalExamples === 0) return [];

        // Count how many examples each term appears in (document frequency)
        $docFreq = [];
        foreach ($examples as $example) {
            $terms = $this->tokenize($example['ocr_text'] ?? '');
            foreach (array_unique($terms) as $term) {
                $docFreq[$term] = ($docFreq[$term] ?? 0) + 1;
            }
        }

        $weights = [];
        foreach ($docFreq as $termKey => $count) {
            $term    = (string) $termKey;
            $dfRatio = $count / $totalExamples;

            // Skip terms that do not appear consistently across examples
            if ($dfRatio < $this->minDocumentFrequency && $totalExamples > 1) continue;
            if (strlen($term) < 3)                                              continue;
            if ($this->isStopWord($term))                                       continue;

            // Weight in [1.0, 5.0] proportional to how consistently the term appears
            $weights[$term] = [
                'weight' => round(min(5.0, 1.0 + $dfRatio * 4.0), 3),
                'count'  => $count,
            ];
        }

        // Keep the top N highest-weighted terms
        uasort($weights, fn($a, $b) => $b['weight'] <=> $a['weight']);
        return array_slice($weights, 0, $this->maxTerms, true);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function tokenize(string $text): array
    {
        $text  = strtolower($text);
        $words = preg_split('/\s+/', $text) ?: [];
        // Strip common punctuation but keep hyphens inside words
        $words = array_map(fn($w) => trim((string) $w, ".,;:\"'()[]{}!?@#\$%^&*"), $words);
        $words = array_filter($words, fn($w) => strlen((string) $w) >= 3 && !$this->isStopWord((string) $w));
        return array_values(array_unique($words));
    }

    private function isStopWord(string $word): bool
    {
        return in_array($word, self::STOP_WORDS, true);
    }
}
