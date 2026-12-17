<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Agent;

use LaravelSmartOCR\Results\OcrResult;
use LaravelSmartOCR\Services\DocumentClassifier;
use LaravelSmartOCR\Tests\TestCase;

class DocumentClassifierAgentTest extends TestCase
{
    private DocumentClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new DocumentClassifier();
    }

    public function test_classifies_invoice(): void
    {
        $result = OcrResult::fromArray(['text' => "INVOICE\nInvoice Number: INV-001\nBill To: John\nSubtotal: 100\nTotal: 108"]);
        $out = $this->classifier->classify($result, ['invoice', 'receipt', 'contract']);

        $this->assertSame('invoice', $out['type']);
        $this->assertGreaterThan(0, $out['confidence']);
    }

    public function test_classifies_receipt(): void
    {
        $result = OcrResult::fromArray(['text' => "RECEIPT\nThank you for your purchase\nTotal Paid: $25.00\nChange Due: $5.00"]);
        $out = $this->classifier->classify($result, ['invoice', 'receipt', 'contract']);

        $this->assertSame('receipt', $out['type']);
    }

    public function test_classifies_purchase_order(): void
    {
        $result = OcrResult::fromArray(['text' => "Purchase Order\nPO Number: PO-2024-001\nShip To: Warehouse\nDelivery Date: 2024-02-01"]);
        $out = $this->classifier->classify($result, ['invoice', 'purchase_order', 'receipt']);

        $this->assertSame('purchase_order', $out['type']);
    }

    public function test_classifies_bank_statement(): void
    {
        $result = OcrResult::fromArray(['text' => "Bank Statement\nAccount Number: 12345678\nOpening Balance: 1000.00\nClosing Balance: 850.00"]);
        $out = $this->classifier->classify($result, ['invoice', 'bank_statement', 'receipt']);

        $this->assertSame('bank_statement', $out['type']);
    }

    public function test_unknown_document_has_zero_or_low_confidence(): void
    {
        $result = OcrResult::fromArray(['text' => 'Lorem ipsum dolor sit amet consectetur adipiscing elit']);
        $out = $this->classifier->classify($result, ['invoice', 'receipt', 'contract']);

        // All keyword hits should be zero → confidence very low
        $this->assertLessThanOrEqual(0.1, $out['confidence']);
    }

    public function test_returns_scores_for_all_requested_types(): void
    {
        $result = OcrResult::fromArray(['text' => "Invoice total: 100"]);
        $out = $this->classifier->classify($result, ['invoice', 'receipt']);

        $this->assertArrayHasKey('invoice', $out['scores']);
        $this->assertArrayHasKey('receipt', $out['scores']);
    }
}
