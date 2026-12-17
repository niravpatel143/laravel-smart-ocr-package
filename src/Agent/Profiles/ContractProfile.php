<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Profiles;

final class ContractProfile implements DocumentProfile
{
    public function type(): string { return 'contract'; }

    public function extractionSchema(): array
    {
        return [
            'parties'        => ['type' => 'string', 'description' => 'Parties involved in the contract'],
            'effective_date' => ['type' => 'string', 'description' => 'Contract effective date'],
            'expiry_date'    => ['type' => 'string', 'description' => 'Contract expiry or end date'],
            'contract_value' => ['type' => 'number', 'description' => 'Total contract value or amount'],
            'governing_law'  => ['type' => 'string', 'description' => 'Governing law or jurisdiction'],
            'payment_terms'  => ['type' => 'string', 'description' => 'Payment terms or schedule'],
        ];
    }

    public function requiredFields(): array
    {
        return ['parties', 'effective_date'];
    }

    public function crossFieldChecks(): array
    {
        return [
            'expiry_after_effective' => function (array $data): ?string {
                $effective = $this->parseDate($data['effective_date'] ?? null);
                $expiry    = $this->parseDate($data['expiry_date'] ?? null);

                if ($effective === null || $expiry === null) return null;
                if ($expiry <= $effective) {
                    return 'Expiry date must be after effective date';
                }
                return null;
            },
        ];
    }

    public function failureSuggestions(): array
    {
        return [
            'Verify both parties are named in the document',
            'Confirm effective date is present',
        ];
    }

    private function parseDate(?string $value): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') return null;
        foreach (['Y-m-d', 'd/m/Y', 'm/d/Y', 'M j, Y', 'j M Y'] as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat($fmt, trim($value));
            if ($dt !== false) return $dt;
        }
        return null;
    }
}
