<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use LaravelSmartOCR\Models\WorkflowExecution;
use LaravelSmartOCR\Workflow\Events\WorkflowFailed;
use LaravelSmartOCR\Workflow\Events\WorkflowStarted;
use LaravelSmartOCR\Workflow\WorkflowContext;
use LaravelSmartOCR\Workflow\WorkflowExecutor;
use LaravelSmartOCR\Workflow\WorkflowRegistry;

class ProcessWorkflowJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $timeout = 600;

    public function __construct(
        public readonly string  $workflowName,
        public readonly string  $filePath,
        public readonly array   $inputs       = [],
        public readonly ?int    $executionId  = null,
        public readonly ?string $resumeFromNode = null,
    ) {}

    public function handle(WorkflowRegistry $registry, WorkflowExecutor $executor): void
    {
        $executionId = (string) ($this->executionId ?? uniqid('wf_job_', true));

        event(new WorkflowStarted($this->workflowName, $this->filePath, $executionId));

        $execution = null;
        if ($this->executionId !== null) {
            $execution = WorkflowExecution::find($this->executionId);
        }

        if ($execution === null) {
            $execution = WorkflowExecution::start($this->workflowName, $this->filePath);
        }

        $definition = $registry->get($this->workflowName);

        // Resume from saved context if applicable
        if ($this->resumeFromNode !== null && $execution !== null && $execution->context !== null) {
            $context = WorkflowContext::fromArray($execution->context);
        } else {
            $context = WorkflowContext::withFile($this->filePath, $this->inputs);
        }

        $execution?->markRunning($definition->entryNode);

        $result = $executor->run($definition, $context);

        if ($result->isCompleted() || $result->needsReview()) {
            $execution?->markCompleted($context);
        } else {
            $execution?->markFailed($result->error ?? 'Workflow failed');
        }
    }

    public function backoff(): array
    {
        return [30, 60, 120];
    }

    public function failed(\Throwable $e): void
    {
        $executionId = (string) ($this->executionId ?? 'unknown');

        event(new WorkflowFailed($this->workflowName, $e->getMessage(), $executionId));

        if ($this->executionId !== null) {
            $execution = WorkflowExecution::find($this->executionId);
            $execution?->markFailed($e->getMessage());
        }
    }
}
