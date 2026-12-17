<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use LaravelSmartOCR\Extraction\Engines\RulesEngine;
use LaravelSmartOCR\Results\OcrResult;
use LaravelSmartOCR\Training\Extraction\TrainedRulesEngine;
use LaravelSmartOCR\Training\Models\TrainedAgent;
use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class ExtractNode implements WorkflowNode
{
    public function __construct(private readonly array $config = []) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        /** @var OcrResult|null $ocrResult */
        $ocrResult = $context->getObject('ocr_result');

        if ($ocrResult === null) {
            $text = $context->get('ocr.text', '');
            if ($text === '') {
                return NodeResult::failed('extract', 'No OCR result or text found in context.');
            }
            $ocrResult = OcrResult::fromArray(['text' => $text, 'provider' => 'unknown']);
        }

        $schema  = $this->config['fields'] ?? [];
        $engine  = $this->config['engine'] ?? 'rules';

        $rulesEngine = new RulesEngine();

        if ($engine === 'trained' && ! empty($this->config['trained_agent'])) {
            $trainedAgent = TrainedAgent::findByName($this->config['trained_agent']);
            if ($trainedAgent !== null) {
                $patterns = $trainedAgent->learnedPatterns()
                    ->where('is_active', true)
                    ->orderByDesc('precision_score')
                    ->get()
                    ->all();
                $extractor = new TrainedRulesEngine($rulesEngine, $patterns);
            } else {
                $extractor = $rulesEngine;
            }
        } else {
            $extractor = $rulesEngine;
        }

        $fields = $extractor->extract($ocrResult, ['properties' => $schema]);

        return NodeResult::completed('extract', [
            'extraction' => [
                'fields' => $fields,
            ],
        ]);
    }
}
