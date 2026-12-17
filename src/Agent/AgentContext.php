<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent;

use LaravelSmartOCR\Results\OcrResult;

final class AgentContext
{
    public ?OcrResult $ocrResult = null;
    public string  $detectedType               = 'unknown';
    public float   $classificationConfidence   = 0.0;
    public array   $extractedData              = [];
    public array   $fieldConfidence            = [];
    public array   $validationIssues           = [];
    public array   $suggestedActions           = [];
    public bool    $isDuplicate                = false;
    public ?string $duplicateMatchType         = null;
    public ?string $duplicateMatchedId         = null;
    public string  $selectedDriver             = '';
    public array   $warnings                   = [];
    public array   $errors                     = [];

    public function addWarning(string $message): void
    {
        $this->warnings[] = $message;
    }

    public function addError(string $message): void
    {
        $this->errors[] = $message;
    }

    public function addSuggestedAction(string $action): void
    {
        if (! in_array($action, $this->suggestedActions, true)) {
            $this->suggestedActions[] = $action;
        }
    }
}
