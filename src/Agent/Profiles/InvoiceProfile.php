<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Profiles;

final class InvoiceProfile implements DocumentProfile
{
    public function type(): string { return 'invoice'; }

    public function extractionSchema(): array
    {
        return [
            'invoice_number' => ['type' => 'string',  'description' => 'Invoice number or reference'],
            'invoice_date'   => ['type' => 'string',  'description' => 'Invoice date'],
            'due_date'       => ['type' => 'string',  'description' => 'Payment due date'],
            'vendor'         => ['type' => 'string',  'description' => 'Vendor or supplier name'],
            'bill_to'        => ['type' => 'string',  'description' => 'Bill to customer name'],
            'subtotal'       => ['type' => 'number',  'description' => 'Subtotal amount before tax'],
            'tax'            => ['type' => 'number',  'description' => 'Tax amount'],
            'tax_rate'       => ['type' => 'number',  'description' => 'Tax rate percentage'],
            'total'          => ['type' => 'number',  'description' => 'Total amount due'],
            'currency'       => ['type' => 'string',  'description' => 'Currency code or symbol'],
            'po_number'      => ['type' => 'string',  'description' => 'Purchase order number'],
        ];
    }

    public function requiredFields(): array
    {
        return ['invoice_number', 'invoice_date', 'vendor', 'total'];
    }

    public function crossFieldChecks(): array
    {
        return [
            'totals_match' => function (array $data): ?string {
                $subtotal = $this->toFloat($data['subtotal'] ?? null);
                $tax      = $this->toFloat($data['tax'] ?? null);
                $total    = $this->toFloat($data['total'] ?? null);

                if ($subtotal === null || $tax === null || $total === null) {
                    return null; // cannot check
                }

                $expected = round($subtotal + $tax, 2);
                if (abs($expected - $total) > 0.02) {
                    return "Total ({$total}) does not equal subtotal ({$subtotal}) + tax ({$tax}) = {$expected}";
                }

                return null;
            },

            'due_date_after_invoice_date' => function (array $data): ?string {
                $invoice = $this->parseDate($data['invoice_date'] ?? null);
                $due     = $this->parseDate($data['due_date'] ?? null);

                if ($invoice === null || $due === null) {
                    return null;
                }

                if ($due < $invoice) {
                    return 'Due date cannot be before invoice date';
                }

                return null;
            },

            'tax_non_negative' => function (array $data): ?string {
                $tax = $this->toFloat($data['tax'] ?? null);
                if ($tax !== null && $tax < 0) {
                    return 'Tax amount cannot be negative';
                }
                return null;
            },
        ];
    }

    public function failureSuggestions(): array
    {
        return [
            'Verify invoice number is present on the document',
            'Check that vendor name is clearly visible',
            'Confirm total amount matches line items',
        ];
    }

    private function toFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') return null;
        $clean = preg_replace('/[^0-9.\-]/', '', (string) $value);
        return is_numeric($clean) ? (float) $clean : null;
    }

    private function parseDate(?string $value): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') return null;
        $formats = ['Y-m-d', 'd/m/Y', 'm/d/Y', 'd-m-Y', 'M j, Y', 'j M Y', 'Y/m/d'];
        foreach ($formats as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat($fmt, trim($value));
            if ($dt !== false) return $dt;
        }
        return null;
    }
}
