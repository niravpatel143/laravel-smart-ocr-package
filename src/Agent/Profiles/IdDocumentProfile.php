<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Profiles;

final class IdDocumentProfile implements DocumentProfile
{
    public function type(): string { return 'id'; }

    public function extractionSchema(): array
    {
        return [
            'full_name'      => ['type' => 'string', 'description' => 'Full name on the document'],
            'document_number'=> ['type' => 'string', 'description' => 'Document or ID number'],
            'date_of_birth'  => ['type' => 'string', 'description' => 'Date of birth'],
            'issue_date'     => ['type' => 'string', 'description' => 'Issue date'],
            'expiry_date'    => ['type' => 'string', 'description' => 'Expiry date'],
            'nationality'    => ['type' => 'string', 'description' => 'Nationality or country'],
            'gender'         => ['type' => 'string', 'description' => 'Gender'],
        ];
    }

    public function requiredFields(): array
    {
        return ['full_name', 'document_number'];
    }

    public function crossFieldChecks(): array
    {
        return [
            'not_expired' => function (array $data): ?string {
                $expiry = $this->parseDate($data['expiry_date'] ?? null);
                if ($expiry === null) return null;
                if ($expiry < new \DateTimeImmutable()) {
                    return 'Identity document has expired';
                }
                return null;
            },
        ];
    }

    public function failureSuggestions(): array
    {
        return [
            'Ensure document is fully visible and not cropped',
            'Verify document number field is readable',
        ];
    }

    private function parseDate(?string $value): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') return null;
        foreach (['Y-m-d', 'd/m/Y', 'm/d/Y', 'M j, Y', 'j M Y', 'd M Y'] as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat($fmt, trim($value));
            if ($dt !== false) return $dt;
        }
        return null;
    }
}
