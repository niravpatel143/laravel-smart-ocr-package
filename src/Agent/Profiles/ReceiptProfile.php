<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Profiles;

final class ReceiptProfile implements DocumentProfile
{
    public function type(): string { return 'receipt'; }

    public function extractionSchema(): array
    {
        return [
            'merchant'       => ['type' => 'string', 'description' => 'Merchant or store name'],
            'receipt_number' => ['type' => 'string', 'description' => 'Receipt number or transaction ID'],
            'date'           => ['type' => 'string', 'description' => 'Receipt date'],
            'time'           => ['type' => 'string', 'description' => 'Receipt time'],
            'subtotal'       => ['type' => 'number', 'description' => 'Subtotal before tax'],
            'tax'            => ['type' => 'number', 'description' => 'Tax amount'],
            'total'          => ['type' => 'number', 'description' => 'Total amount paid'],
            'payment_method' => ['type' => 'string', 'description' => 'Payment method used'],
            'cashier'        => ['type' => 'string', 'description' => 'Cashier or server name'],
        ];
    }

    public function requiredFields(): array
    {
        return ['merchant', 'date', 'total'];
    }

    public function crossFieldChecks(): array
    {
        return [
            'totals_match' => function (array $data): ?string {
                $subtotal = $this->toFloat($data['subtotal'] ?? null);
                $tax      = $this->toFloat($data['tax'] ?? null);
                $total    = $this->toFloat($data['total'] ?? null);

                if ($subtotal === null || $tax === null || $total === null) {
                    return null;
                }

                $expected = round($subtotal + $tax, 2);
                if (abs($expected - $total) > 0.02) {
                    return "Total ({$total}) does not equal subtotal ({$subtotal}) + tax ({$tax})";
                }

                return null;
            },
        ];
    }

    public function failureSuggestions(): array
    {
        return [
            'Verify merchant name is readable',
            'Confirm total amount is captured',
        ];
    }

    private function toFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') return null;
        $clean = preg_replace('/[^0-9.\-]/', '', (string) $value);
        return is_numeric($clean) ? (float) $clean : null;
    }
}
