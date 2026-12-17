<?php declare(strict_types=1);

namespace LaravelSmartOCR\Models;

use Illuminate\Database\Eloquent\Model;
use LaravelSmartOCR\Workflow\WorkflowContext;

class WorkflowExecution extends Model
{
    protected $table = 'workflow_executions';

    protected $fillable = [
        'workflow_name',
        'status',
        'file_path',
        'context',
        'current_node',
        'error_message',
        'started_at',
        'completed_at',
        'metadata',
    ];

    protected $casts = [
        'context'      => 'array',
        'metadata'     => 'array',
        'started_at'   => 'datetime',
        'completed_at' => 'datetime',
    ];

    // ── Factory helpers ───────────────────────────────────────────────────

    public static function start(string $workflowName, string $filePath, array $metadata = []): self
    {
        return self::create([
            'workflow_name' => $workflowName,
            'status'        => 'pending',
            'file_path'     => $filePath,
            'started_at'    => now(),
            'metadata'      => $metadata ?: null,
        ]);
    }

    // ── State transitions ─────────────────────────────────────────────────

    public function markRunning(string $currentNode): void
    {
        $this->update([
            'status'       => 'running',
            'current_node' => $currentNode,
            'started_at'   => $this->started_at ?? now(),
        ]);
    }

    public function markPaused(string $currentNode, WorkflowContext $ctx): void
    {
        $this->update([
            'status'       => 'paused',
            'current_node' => $currentNode,
            'context'      => $ctx->toArray(),
        ]);
    }

    public function markCompleted(WorkflowContext $ctx): void
    {
        $this->update([
            'status'       => 'completed',
            'context'      => $ctx->toArray(),
            'completed_at' => now(),
        ]);
    }

    public function markFailed(string $error): void
    {
        $this->update([
            'status'        => 'failed',
            'error_message' => $error,
            'completed_at'  => now(),
        ]);
    }

    // ── State helpers ─────────────────────────────────────────────────────

    public function isPending(): bool   { return $this->status === 'pending'; }
    public function isRunning(): bool   { return $this->status === 'running'; }
    public function isPaused(): bool    { return $this->status === 'paused'; }
    public function isCompleted(): bool { return $this->status === 'completed'; }
    public function isFailed(): bool    { return $this->status === 'failed'; }
}
