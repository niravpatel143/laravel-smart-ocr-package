<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow;

use Illuminate\Contracts\Container\Container;
use LaravelSmartOCR\Services\DocumentClassifier;
use LaravelSmartOCR\Services\OCRManager;
use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\Events\WorkflowNodeExecuted;
use LaravelSmartOCR\Workflow\Exceptions\WorkflowException;
use LaravelSmartOCR\Workflow\Exceptions\WorkflowTimeoutException;
use LaravelSmartOCR\Workflow\Nodes\AgentNode;
use LaravelSmartOCR\Workflow\Nodes\ClassifierNode;
use LaravelSmartOCR\Workflow\Nodes\ConditionNode;
use LaravelSmartOCR\Workflow\Nodes\CustomNode;
use LaravelSmartOCR\Workflow\Nodes\DuplicateCheckNode;
use LaravelSmartOCR\Workflow\Nodes\EventNode;
use LaravelSmartOCR\Workflow\Nodes\ExtractNode;
use LaravelSmartOCR\Workflow\Nodes\HumanReviewNode;
use LaravelSmartOCR\Workflow\Nodes\InputNode;
use LaravelSmartOCR\Workflow\Nodes\OcrNode;
use LaravelSmartOCR\Workflow\Nodes\OutputNode;
use LaravelSmartOCR\Workflow\Nodes\PatternMatcherNode;
use LaravelSmartOCR\Workflow\Nodes\TransformNode;
use LaravelSmartOCR\Workflow\Nodes\ValidationNode;

final class WorkflowExecutor
{
    public function __construct(private readonly Container $container) {}

    public function run(WorkflowDefinition $definition, WorkflowContext $context): WorkflowResult
    {
        $startMs       = microtime(true) * 1000;
        $currentNodeId = $definition->entryNode;
        $stepCount     = 0;
        $maxSteps      = (int) config('smart-ocr.workflow.max_steps', 50);
        $nodeReports   = [];
        $executionId   = uniqid('wf_', true);

        while ($currentNodeId !== null) {
            if ($stepCount >= $maxSteps) {
                throw new WorkflowTimeoutException($maxSteps);
            }

            $nodeDef = $definition->node($currentNodeId);
            if ($nodeDef === null) {
                throw new WorkflowException("Node not found: {$currentNodeId}");
            }

            $node = $this->resolveNode($nodeDef);

            $nodeStartMs = microtime(true) * 1000;

            try {
                $result = $node->execute($context);
            } catch (\Throwable $e) {
                $retryCount = $context->getRetryCount($currentNodeId);
                $maxRetries = (int) ($nodeDef['retry'] ?? 0);

                if ($maxRetries > $retryCount) {
                    $context->incrementRetry($currentNodeId);
                    // retry same node — do NOT increment stepCount so retry doesn't cost extra step
                    continue;
                }

                $result = NodeResult::failed($currentNodeId, $e->getMessage());
            }

            $durationMs = (microtime(true) * 1000) - $nodeStartMs;
            $result     = $result->withDuration($durationMs);

            $context->recordNodeOutput($currentNodeId, $result);
            $nodeReports[$currentNodeId] = $result;

            event(new WorkflowNodeExecuted($definition->name, $currentNodeId, $result));

            if ($result->isFailed()) {
                $onFailure = $nodeDef['on_failure'] ?? 'fail';

                if ($onFailure === 'skip') {
                    $currentNodeId = $nodeDef['next'] ?? null;
                } elseif ($onFailure !== 'fail' && is_string($onFailure)) {
                    // on_failure is a node id
                    $currentNodeId = $onFailure;
                } else {
                    // Default: fail the whole workflow
                    $totalMs = (microtime(true) * 1000) - $startMs;
                    return new WorkflowResult(
                        workflowName:    $definition->name,
                        status:          'failed',
                        nodeReports:     $nodeReports,
                        totalDurationMs: $totalMs,
                        context:         $context,
                        failedAt:        $currentNodeId,
                        error:           $result->error,
                    );
                }
            } elseif ($result->wasBranched()) {
                $currentNodeId = $result->nextNode;
            } else {
                $currentNodeId = $this->determineNext($result, $nodeDef);
            }

            $stepCount++;
        }

        $totalMs = (microtime(true) * 1000) - $startMs;

        // Determine overall status
        $status = 'completed';
        foreach ($nodeReports as $nr) {
            if ($nr->needsHumanReview()) {
                $status = 'needs_review';
                break;
            }
        }

        return new WorkflowResult(
            workflowName:    $definition->name,
            status:          $status,
            nodeReports:     $nodeReports,
            totalDurationMs: $totalMs,
            context:         $context,
        );
    }

    // ── Node resolution ───────────────────────────────────────────────────

    private function resolveNode(array $nodeDef): WorkflowNode
    {
        $type   = $nodeDef['type'] ?? '';
        $config = $nodeDef['config'] ?? [];
        $id     = $nodeDef['id'] ?? 'unknown';

        // Built-in type shortcuts (also handles FQN class names)
        return match ($type) {
            InputNode::class,
            'input'    => new InputNode($config),

            OcrNode::class,
            'ocr'      => new OcrNode($this->container->make(OCRManager::class), $config),

            ClassifierNode::class,
            'classify' => new ClassifierNode(new DocumentClassifier(), $config),

            AgentNode::class,
            'agent'    => new AgentNode($this->container->make(OCRManager::class), $config),

            ExtractNode::class,
            'extract'  => new ExtractNode($config),

            PatternMatcherNode::class,
            'patterns' => new PatternMatcherNode($config),

            ConditionNode::class,
            'condition' => new ConditionNode($id, $config),

            ValidationNode::class,
            'validate'  => new ValidationNode($config),

            DuplicateCheckNode::class,
            'dup-check' => new DuplicateCheckNode($config),

            HumanReviewNode::class,
            'review'    => new HumanReviewNode($config),

            TransformNode::class,
            'transform' => new TransformNode(
                $id,
                $config['fn'] ?? static fn($v) => $v,
                $config,
            ),

            OutputNode::class,
            'output'    => new OutputNode($config),

            EventNode::class,
            'event'     => new EventNode($id, $config),

            CustomNode::class,
            'custom'    => new CustomNode($id, $this->container, $config),

            default => $this->resolveCustomNode($type, $id, $config),
        };
    }

    private function resolveCustomNode(string $type, string $id, array $config): WorkflowNode
    {
        // Try resolving as a fully-qualified class name from container
        if (class_exists($type)) {
            $instance = $this->container->make($type);
            if ($instance instanceof WorkflowNode) {
                return $instance;
            }
        }

        throw new WorkflowException("Cannot resolve node type '{$type}' for node '{$id}'.");
    }

    private function determineNext(NodeResult $result, array $nodeDef): ?string
    {
        return $nodeDef['next'] ?? null;
    }
}
