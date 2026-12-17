<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Duplicate;

final class DuplicateDetector
{
    /** @var callable|null */
    private $lookupCallback = null;

    /**
     * Register a developer-provided lookup callback.
     *
     * The callback receives an array of document fingerprints and should return
     * null (no match) or the matched document identifier string.
     *
     * Example:
     *   ->withLookup(function (array $fingerprint): ?string {
     *       $existing = Invoice::where('number', $fingerprint['invoice_number'])->first();
     *       return $existing?->id;
     *   });
     */
    public function withLookup(callable $callback): self
    {
        $clone = clone $this;
        $clone->lookupCallback = $callback;
        return $clone;
    }

    /**
     * Check whether the document is a duplicate.
     *
     * Returns ['duplicate' => bool, 'match_type' => string|null, 'matched_id' => string|null].
     */
    public function check(string $filePath, array $extractedData, string $documentType): DuplicateResult
    {
        $fingerprint = $this->buildFingerprint($filePath, $extractedData, $documentType);

        if ($this->lookupCallback !== null) {
            $matchedId = ($this->lookupCallback)($fingerprint);

            if ($matchedId !== null) {
                $matchType = $this->detectMatchType($extractedData, $documentType);
                return new DuplicateResult(true, $matchType, (string) $matchedId, $fingerprint);
            }
        }

        return new DuplicateResult(false, null, null, $fingerprint);
    }

    private function buildFingerprint(string $filePath, array $data, string $type): array
    {
        return [
            'file_hash'      => file_exists($filePath) ? hash_file('sha256', $filePath) : null,
            'document_type'  => $type,
            'invoice_number' => $data['invoice_number'] ?? $data['po_number'] ?? $data['receipt_number'] ?? null,
            'vendor'         => $data['vendor'] ?? $data['supplier'] ?? $data['merchant'] ?? null,
            'total'          => $data['total'] ?? null,
            'date'           => $data['invoice_date'] ?? $data['date'] ?? $data['po_date'] ?? null,
        ];
    }

    private function detectMatchType(array $data, string $type): string
    {
        return match (true) {
            isset($data['invoice_number']) => 'invoice_number',
            isset($data['po_number'])      => 'po_number',
            isset($data['receipt_number']) => 'receipt_number',
            default                        => 'file_hash',
        };
    }
}
