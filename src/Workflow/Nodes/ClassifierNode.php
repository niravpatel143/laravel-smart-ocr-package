<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use LaravelSmartOCR\Results\OcrResult;
use LaravelSmartOCR\Services\DocumentClassifier;
use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class ClassifierNode implements WorkflowNode
{
    public function __construct(
        private readonly DocumentClassifier $classifier,
        private readonly array              $config = [],
    ) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        /** @var OcrResult|null $ocrResult */
        $ocrResult = $context->getObject('ocr_result');

        if ($ocrResult === null) {
            // Build a minimal OcrResult from text in context
            $text = $context->get('ocr.text');
            if ($text === null || $text === '') {
                return NodeResult::failed('classify', 'No OCR result or text found in context. Run OcrNode first.');
            }
            $ocrResult = OcrResult::fromArray(['text' => $text, 'provider' => 'unknown']);
        }

        $result = $this->classifier->classify($ocrResult);

        $minConfidence = (float) ($this->config['minimum_confidence'] ?? 0.6);
        $expectedType  = $this->config['expected_type'] ?? null;
        $uncertain     = false;

        if ($result['confidence'] < $minConfidence && $expectedType === null) {
            $uncertain = true;
        }

        return NodeResult::completed('classify', [
            'classification' => [
                'type'       => $result['type'] ?? 'other',
                'confidence' => $result['confidence'] ?? 0.0,
                'all_scores' => $result['scores'] ?? [],
                'uncertain'  => $uncertain,
            ],
        ]);
    }
}
