<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use LaravelSmartOCR\Services\OCRManager;
use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class OcrNode implements WorkflowNode
{
    public function __construct(
        private readonly OCRManager $manager,
        private readonly array      $config = [],
    ) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        $filePath = $context->get('input.file_path');

        if ($filePath === null || $filePath === '') {
            return NodeResult::failed('ocr', 'No file_path found in context.');
        }

        $driver   = $this->config['driver'] ?? null;
        $language = $this->config['language'] ?? null;
        $fallback = $this->config['fallback'] ?? null;

        try {
            $builder = $driver
                ? $this->manager->driver($driver)
                : $this->manager->driver();

            if ($language !== null) {
                $builder = $builder->language($language);
            }

            if ($fallback !== null) {
                $builder = $builder->fallback($fallback);
            }

            $ocrResult = $builder->read($filePath);
        } catch (\Throwable $e) {
            // Try fallback driver if primary fails
            if ($fallback !== null) {
                try {
                    $ocrResult = $this->manager->driver($fallback)->read($filePath);
                } catch (\Throwable $fallbackE) {
                    return NodeResult::failed('ocr', 'OCR failed: ' . $e->getMessage());
                }
            } else {
                return NodeResult::failed('ocr', 'OCR failed: ' . $e->getMessage());
            }
        }

        $context->setObject('ocr_result', $ocrResult);

        return NodeResult::completed('ocr', [
            'ocr' => [
                'text'        => $ocrResult->text(),
                'provider'    => $ocrResult->provider(),
                'confidence'  => $ocrResult->confidence(),
                'pages_count' => count($ocrResult->pages()),
            ],
        ]);
    }
}
