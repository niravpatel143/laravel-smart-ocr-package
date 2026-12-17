<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow;

final class NodeResult
{
    private function __construct(
        public readonly string  $nodeId,
        public readonly string  $status,
        public readonly array   $output,
        public readonly ?string $nextNode,
        public readonly ?string $error,
        public readonly float   $durationMs,
    ) {}

    public static function completed(string $nodeId, array $output = [], float $ms = 0.0): self
    {
        return new self($nodeId, 'completed', $output, null, null, $ms);
    }

    public static function skipped(string $nodeId, float $ms = 0.0): self
    {
        return new self($nodeId, 'skipped', [], null, null, $ms);
    }

    public static function failed(string $nodeId, string $error, float $ms = 0.0): self
    {
        return new self($nodeId, 'failed', [], null, $error, $ms);
    }

    public static function needsReview(string $nodeId, array $output = [], float $ms = 0.0): self
    {
        return new self($nodeId, 'needs_review', $output, null, null, $ms);
    }

    public static function branched(string $nodeId, string $nextNode, array $output = [], float $ms = 0.0): self
    {
        return new self($nodeId, 'branched', $output, $nextNode, null, $ms);
    }

    public function withDuration(float $ms): self
    {
        return new self(
            $this->nodeId,
            $this->status,
            $this->output,
            $this->nextNode,
            $this->error,
            $ms,
        );
    }

    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function isSkipped(): bool
    {
        return $this->status === 'skipped';
    }

    public function wasBranched(): bool
    {
        return $this->status === 'branched';
    }

    public function needsHumanReview(): bool
    {
        return $this->status === 'needs_review';
    }

    public function toArray(): array
    {
        return [
            'node_id'     => $this->nodeId,
            'status'      => $this->status,
            'output'      => $this->output,
            'next_node'   => $this->nextNode,
            'error'       => $this->error,
            'duration_ms' => $this->durationMs,
        ];
    }
}
