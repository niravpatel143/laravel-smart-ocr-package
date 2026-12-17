<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Profiles;

final class PurchaseOrderProfile implements DocumentProfile
{
    public function type(): string { return 'purchase_order'; }

    public function extractionSchema(): array
    {
        return [
            'po_number'      => ['type' => 'string', 'description' => 'Purchase order number'],
            'po_date'        => ['type' => 'string', 'description' => 'Purchase order date'],
            'supplier'       => ['type' => 'string', 'description' => 'Supplier or vendor name'],
            'buyer'          => ['type' => 'string', 'description' => 'Buyer or company name'],
            'delivery_date'  => ['type' => 'string', 'description' => 'Expected delivery date'],
            'subtotal'       => ['type' => 'number', 'description' => 'Subtotal amount'],
            'tax'            => ['type' => 'number', 'description' => 'Tax amount'],
            'total'          => ['type' => 'number', 'description' => 'Total order amount'],
            'currency'       => ['type' => 'string', 'description' => 'Currency'],
            'payment_terms'  => ['type' => 'string', 'description' => 'Payment terms'],
        ];
    }

    public function requiredFields(): array
    {
        return ['po_number', 'supplier', 'total'];
    }

    public function crossFieldChecks(): array
    {
        return [];
    }

    public function failureSuggestions(): array
    {
        return [
            'Confirm PO number is present',
            'Verify supplier name is captured',
        ];
    }
}
