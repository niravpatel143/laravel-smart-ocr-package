<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use LaravelSmartOCR\Agent\DocumentAgent;
use LaravelSmartOCR\Services\OCRManager;
use LaravelSmartOCR\Training\Models\TrainedAgent;
use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class AgentNode implements WorkflowNode
{
    public function __construct(
        private readonly OCRManager $manager,
        private readonly array      $config = [],
    ) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        $filePath = $context->get('input.file_path');

        if ($filePath === null || $filePath === '') {
            return NodeResult::failed('agent', 'No file_path found in context.');
        }

        $agent = new DocumentAgent($this->manager, $filePath, config('smart-ocr', []));

        // Apply configuration
        if (! empty($this->config['expect'])) {
            $agent = $agent->expect($this->config['expect']);
        }

        if (! empty($this->config['extract'])) {
            $agent = $agent->extract();
        }

        if (! empty($this->config['validate'])) {
            $rules = is_array($this->config['validate_rules'] ?? null)
                ? $this->config['validate_rules']
                : [];
            $agent = $agent->validate($rules);
        }

        if (! empty($this->config['check_duplicates'])) {
            $agent = $agent->checkDuplicates();
        }

        if (! empty($this->config['driver'])) {
            $agent = $agent->using($this->config['driver']);
        }

        if (! empty($this->config['prefer_drivers'])) {
            $agent = $agent->prefer($this->config['prefer_drivers']);
        }

        if (! empty($this->config['auto_flag'])) {
            $agent = $agent->autoFlag($this->config['auto_flag']);
        }

        if (! empty($this->config['trained_agent'])) {
            $agent = $agent->withTrainedAgent($this->config['trained_agent']);
        }

        $agentResult = $agent->run();

        $context->setObject('agent_result', $agentResult);

        $output = [
            'agent_result' => [
                'status'           => $agentResult->status,
                'data'             => $agentResult->data,
                'document_type'    => $agentResult->documentType,
                'confidence'       => $agentResult->confidence,
                'issues'           => array_map(fn($i) => $i->toArray(), $agentResult->issues),
                'suggested_actions'=> $agentResult->suggestedActions,
            ],
        ];

        return match ($agentResult->status) {
            'completed'           => NodeResult::completed('agent', $output),
            'needs_review',
            'partially_completed' => NodeResult::needsReview('agent', $output),
            default               => NodeResult::failed('agent', "Agent returned status: {$agentResult->status}"),
        };
    }
}
