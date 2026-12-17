<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Nodes;

use Illuminate\Support\Facades\Validator;
use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowContext;

final class ValidationNode implements WorkflowNode
{
    public function __construct(private readonly array $config = []) {}

    public function execute(WorkflowContext $context): NodeResult
    {
        $rules   = $this->config['rules'] ?? [];
        $dataKey = $this->config['data_key'] ?? null;

        // Resolve data to validate
        $data = null;
        if ($dataKey !== null) {
            $data = $context->get($dataKey);
        }

        // Try common fallbacks
        if ($data === null) {
            $data = $context->get('agent_result.data');
        }
        if ($data === null) {
            $data = $context->get('extraction.fields');
        }

        if (! is_array($data)) {
            return NodeResult::failed('validate', 'No data found to validate.');
        }

        if (empty($rules)) {
            return NodeResult::completed('validate', [
                'validation' => [
                    'passed' => true,
                    'errors' => [],
                    'issues' => [],
                ],
            ]);
        }

        $validator = Validator::make($data, $rules);

        $passed = ! $validator->fails();
        $errors = $validator->errors()->toArray();
        $issues = [];
        foreach ($errors as $field => $messages) {
            foreach ($messages as $msg) {
                $issues[] = ['field' => $field, 'message' => $msg];
            }
        }

        return NodeResult::completed('validate', [
            'validation' => [
                'passed' => $passed,
                'errors' => $errors,
                'issues' => $issues,
            ],
        ]);
    }
}
