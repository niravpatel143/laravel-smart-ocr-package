<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent;

use LaravelSmartOCR\Agent\Duplicate\DuplicateDetector;
use LaravelSmartOCR\Agent\Profiles\DocumentProfile;
use LaravelSmartOCR\Agent\Profiles\ProfileRegistry;
use LaravelSmartOCR\Agent\Reports\ExecutionReport;
use LaravelSmartOCR\Agent\Reports\ReportStep;
use LaravelSmartOCR\Agent\Validation\AgentValidator;
use LaravelSmartOCR\Agent\Validation\ValidationIssue;
use LaravelSmartOCR\Extraction\Engines\RulesEngine;
use LaravelSmartOCR\Services\DocumentClassifier;
use LaravelSmartOCR\Services\OCRManager;
use LaravelSmartOCR\Training\Classification\TrainedClassifier;
use LaravelSmartOCR\Training\Extraction\TrainedRulesEngine;
use LaravelSmartOCR\Training\Models\TrainedAgent;
use LaravelSmartOCR\Training\Profiles\TrainedDocumentProfile;

final class AgentExecutor
{
    private ProfileRegistry    $profiles;
    private AgentValidator     $validator;
    private DocumentClassifier $classifier;
    private ?TrainedAgent      $trainedAgent = null;

    public function __construct(
        private readonly OCRManager        $manager,
        private readonly AgentPlanner      $planner,
        private readonly DuplicateDetector $duplicateDetector,
    ) {
        $this->profiles   = new ProfileRegistry();
        $this->validator  = new AgentValidator();
        $this->classifier = new DocumentClassifier();
    }

    public function setTrainedAgent(TrainedAgent $agent): void
    {
        $this->trainedAgent = $agent;
        // Register the trained profile so the registry can resolve it
        $this->profiles->register(new TrainedDocumentProfile($agent));
    }

    public function execute(
        string   $filePath,
        string   $selectedDriver,
        array    $steps,
        string   $expectedType,
        bool     $doExtract,
        bool     $doValidate,
        bool     $checkDuplicates,
        ?string  $schema,
        array    $validationRules,
        array    $config,
    ): AgentResult {
        $startTime  = microtime(true);
        $context    = new AgentContext();
        $stepReport = [];

        $context->selectedDriver = $selectedDriver;

        foreach ($steps as $step) {
            $stepStart = microtime(true);

            try {
                $skip = $this->runStep(
                    $step, $context, $filePath, $selectedDriver,
                    $expectedType, $doExtract, $doValidate,
                    $checkDuplicates, $schema, $validationRules, $config
                );

                $stepReport[] = new ReportStep(
                    name:       $step,
                    status:     $skip ? 'skipped' : 'completed',
                    durationMs: (microtime(true) - $stepStart) * 1000,
                );
            } catch (\Throwable $e) {
                $stepReport[] = new ReportStep(
                    name:       $step,
                    status:     'failed',
                    durationMs: (microtime(true) - $stepStart) * 1000,
                    note:       $e->getMessage(),
                );
                $context->addError("Step '{$step}' failed: " . $e->getMessage());
            }
        }

        $totalMs         = (microtime(true) - $startTime) * 1000;
        $validationPassed = empty($context->validationIssues);
        $validationStatus = $doValidate
            ? ($validationPassed ? 'passed' : 'failed')
            : 'skipped';

        $status = $this->resolveStatus($context, $doValidate);

        $report = new ExecutionReport(
            steps:            $stepReport,
            durationMs:       $totalMs,
            driver:           $context->selectedDriver,
            classification:   $context->detectedType,
            validationStatus: $validationStatus,
            warnings:         $context->warnings,
            errors:           $context->errors,
        );

        return new AgentResult(
            documentType:    $context->detectedType,
            status:          $status,
            data:            $context->extractedData,
            issues:          $context->validationIssues,
            suggestedActions:$context->suggestedActions,
            executionReport: $report,
            confidence:      $context->fieldConfidence,
            ocrText:         $context->ocrResult?->text(),
        );
    }

    /**
     * @return bool true when step was skipped, false when it ran
     */
    private function runStep(
        string       $step,
        AgentContext $ctx,
        string       $filePath,
        string       $selectedDriver,
        string       $expectedType,
        bool         $doExtract,
        bool         $doValidate,
        bool         $checkDuplicates,
        ?string      $schema,
        array        $validationRules,
        array        $config,
    ): bool {
        switch ($step) {
            case 'inspect':
                // File existence and size are already validated before execution
                return false;

            case 'classify':
                $ocrResult = $ctx->ocrResult ?? $this->manager->driver($selectedDriver)->read($filePath);
                $ctx->ocrResult = $ocrResult;

                $types      = $this->profiles->types();
                $classifier = $this->resolveClassifier();
                $result     = $classifier->classify($ocrResult, $types);

                $minConf = (float) ($config['agent']['classification']['minimum_confidence'] ?? 0.60);

                $belowConf = $result['confidence'] < $minConf;
                $isOther   = ($result['type'] ?? '') === 'other';

                if (($belowConf || $isOther) && $expectedType !== 'unknown') {
                    // Low-confidence but developer provided a hint — trust the hint
                    $ctx->detectedType             = $expectedType;
                    $ctx->classificationConfidence = $result['confidence'];
                } elseif ($belowConf || $isOther) {
                    // Low-confidence and no hint — mark as unknown so review is triggered
                    $ctx->detectedType             = 'unknown';
                    $ctx->classificationConfidence = $result['confidence'];
                } else {
                    $ctx->detectedType             = $result['type'] ?? 'unknown';
                    $ctx->classificationConfidence = (float) ($result['confidence'] ?? 0.0);
                }

                return false;

            case 'select_driver':
                // Driver was already selected by the planner; nothing to do at runtime
                $ctx->selectedDriver = $selectedDriver;
                return false;

            case 'extract_text':
                if ($ctx->ocrResult === null) {
                    $ctx->ocrResult = $this->manager->driver($selectedDriver)->read($filePath);
                }
                return false;

            case 'extract_fields':
                if (! $doExtract && $schema === null) return true;
                if ($ctx->ocrResult === null) return true;

                $extractionSchema = $this->resolveSchema($schema, $ctx->detectedType);
                if ($extractionSchema === null) return true;

                $engine = $this->resolveExtractionEngine();

                // If trained engine available, extract with per-field precision confidence
                if ($engine instanceof TrainedRulesEngine) {
                    $result  = $engine->extractWithConfidence($ctx->ocrResult, ['properties' => $extractionSchema]);
                    $rawData = $result['data'];
                    $patternConfidence = $result['confidence'];
                } else {
                    $rawData           = $engine->extract($ctx->ocrResult, ['properties' => $extractionSchema]);
                    $patternConfidence = [];
                }

                // Annotate with evidence and confidence from OCR text
                $text = $ctx->ocrResult->text();
                foreach ($rawData as $field => $value) {
                    $ctx->fieldConfidence[$field] = [
                        'value'      => $value,
                        'confidence' => $patternConfidence[$field] ?? null,
                        'evidence'   => $this->findEvidence($text, (string) ($value ?? '')),
                    ];
                }

                $ctx->extractedData = $rawData;
                return false;

            case 'validate_fields':
                if (! $doValidate) return true;

                $profile = $this->profiles->get($ctx->detectedType);
                $mergedRules = array_merge(
                    $this->trainedAgent?->validation_config['rules'] ?? [],
                    $validationRules,
                );
                $issues  = $this->validator->validate($ctx->extractedData, $profile, $mergedRules);
                $ctx->validationIssues = $issues;

                // Add suggestions if profile exists
                if ($profile !== null && ! empty($issues)) {
                    foreach ($profile->failureSuggestions() as $suggestion) {
                        $ctx->addSuggestedAction($suggestion);
                    }
                }
                return false;

            case 'check_duplicates':
                if (! $checkDuplicates) return true;

                $result = $this->duplicateDetector->check($filePath, $ctx->extractedData, $ctx->detectedType);

                if ($result->isDuplicate) {
                    $ctx->isDuplicate       = true;
                    $ctx->duplicateMatchType = $result->matchType;
                    $ctx->duplicateMatchedId = $result->matchedId;
                    $ctx->addSuggestedAction("Duplicate document detected (matched by {$result->matchType})");
                }
                return false;

            case 'generate_report':
                // Report is assembled by execute() after all steps
                return false;

            default:
                return true;
        }
    }

    private function resolveStatus(AgentContext $ctx, bool $doValidate): string
    {
        if ($ctx->isDuplicate) return 'duplicate';

        if (! empty($ctx->errors)) return 'failed';

        if ($doValidate) {
            $hasErrors = array_filter(
                $ctx->validationIssues,
                fn(ValidationIssue $i) => $i->severity === ValidationIssue::SEVERITY_ERROR
            );

            if (! empty($hasErrors)) {
                return 'needs_review';
            }
        }

        if ($ctx->detectedType === 'unknown') {
            return 'needs_review';
        }

        if (! empty($ctx->warnings)) {
            return 'partially_completed';
        }

        return 'completed';
    }

    private function resolveSchema(?string $schema, string $detectedType): ?array
    {
        if ($schema !== null && class_exists($schema)) {
            // Convert class to schema array by reflecting #[Field] attributes
            return $this->schemaFromClass($schema);
        }

        $profile = $this->profiles->get($detectedType);
        return $profile?->extractionSchema();
    }

    private function schemaFromClass(string $className): array
    {
        $schema  = [];
        $reflect = new \ReflectionClass($className);
        $ctor    = $reflect->getConstructor();

        if ($ctor === null) return $schema;

        foreach ($ctor->getParameters() as $param) {
            $name        = $param->getName();
            $description = $name;

            foreach ($param->getAttributes() as $attr) {
                try {
                    $instance = $attr->newInstance();
                    if (property_exists($instance, 'description')) {
                        $description = $instance->description;
                    }
                } catch (\Throwable) {
                    // ignore attribute instantiation failures
                }
            }

            $type = 'string';
            if ($param->hasType()) {
                $typeName = (string) $param->getType();
                $type     = match ($typeName) {
                    'float', 'int' => 'number',
                    'bool'         => 'boolean',
                    default        => 'string',
                };
            }

            $schema[$name] = ['type' => $type, 'description' => $description];
        }

        return $schema;
    }

    private function findEvidence(string $text, string $value): ?string
    {
        if ($value === '' || $value === null) return null;

        $lines = explode("\n", $text);
        foreach ($lines as $line) {
            if (str_contains($line, $value)) {
                return trim($line);
            }
        }

        return null;
    }

    /** Return the extraction engine — trained if a TrainedAgent is set, default otherwise. */
    private function resolveExtractionEngine(): RulesEngine|TrainedRulesEngine
    {
        if ($this->trainedAgent === null) {
            return new RulesEngine();
        }

        $patterns = $this->trainedAgent->learnedPatterns()
            ->where('is_active', true)
            ->orderByDesc('precision_score')
            ->get()
            ->all();

        return new TrainedRulesEngine(new RulesEngine(), $patterns);
    }

    /** Return the classifier — trained if a TrainedAgent is set, default otherwise. */
    private function resolveClassifier(): DocumentClassifier|TrainedClassifier
    {
        if ($this->trainedAgent === null) {
            return $this->classifier;
        }

        $weights = $this->trainedAgent->classificationWeights()->get()->all();

        return new TrainedClassifier($this->classifier, $weights, $this->trainedAgent->document_type);
    }
}
