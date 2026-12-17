<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow;

final class WorkflowContext
{
    private array $data    = [];
    private array $objects = [];
    private array $errors  = [];
    private array $nodeOutputs = [];
    private array $retryCounts = [];

    private function __construct(array $data = [])
    {
        $this->data = $data;
    }

    public static function withFile(string $filePath, array $inputs = []): self
    {
        $ctx = new self($inputs);
        $ctx->set('input.file_path', $filePath);
        return $ctx;
    }

    public static function fromArray(array $data): self
    {
        $ctx = new self();
        $ctx->data         = $data['data']        ?? [];
        $ctx->errors       = $data['errors']       ?? [];
        $ctx->retryCounts  = $data['retry_counts'] ?? [];
        // nodeOutputs: re-hydrate NodeResult objects
        foreach ($data['node_outputs'] ?? [] as $nodeId => $r) {
            $ctx->nodeOutputs[$nodeId] = new NodeResult(
                nodeId:     $r['node_id'],
                status:     $r['status'],
                output:     $r['output'] ?? [],
                nextNode:   $r['next_node'] ?? null,
                error:      $r['error'] ?? null,
                durationMs: $r['duration_ms'] ?? 0.0,
            );
        }
        return $ctx;
    }

    // ── Data access ───────────────────────────────────────────────────────

    public function set(string $key, mixed $value): void
    {
        $this->setNested($this->data, $key, $value);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->getNested($this->data, $key, $default);
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    public function all(): array
    {
        return $this->data;
    }

    public function merge(array $data): void
    {
        foreach ($data as $key => $value) {
            $this->set($key, $value);
        }
    }

    // ── Object storage (non-serializable) ────────────────────────────────

    public function setObject(string $key, object $obj): void
    {
        $this->objects[$key] = $obj;
    }

    public function getObject(string $key): ?object
    {
        return $this->objects[$key] ?? null;
    }

    // ── Error tracking ────────────────────────────────────────────────────

    public function addError(string $message, ?string $nodeId = null): void
    {
        $this->errors[] = ['message' => $message, 'node_id' => $nodeId];
    }

    public function errors(): array
    {
        return $this->errors;
    }

    public function hasErrors(): bool
    {
        return count($this->errors) > 0;
    }

    // ── Node outputs ──────────────────────────────────────────────────────

    public function recordNodeOutput(string $nodeId, NodeResult $result): void
    {
        $this->nodeOutputs[$nodeId] = $result;
        // Merge node's output data into context data
        if (! empty($result->output)) {
            $this->merge($result->output);
        }
    }

    public function getNodeOutput(string $nodeId): ?NodeResult
    {
        return $this->nodeOutputs[$nodeId] ?? null;
    }

    // ── Retry tracking ────────────────────────────────────────────────────

    public function getRetryCount(string $nodeId): int
    {
        return $this->retryCounts[$nodeId] ?? 0;
    }

    public function incrementRetry(string $nodeId): void
    {
        $this->retryCounts[$nodeId] = ($this->retryCounts[$nodeId] ?? 0) + 1;
    }

    // ── Serialization ─────────────────────────────────────────────────────

    public function toArray(): array
    {
        $nodeOutputsArr = [];
        foreach ($this->nodeOutputs as $nodeId => $result) {
            $nodeOutputsArr[$nodeId] = $result->toArray();
        }

        return [
            'data'         => $this->data,
            'errors'       => $this->errors,
            'retry_counts' => $this->retryCounts,
            'node_outputs' => $nodeOutputsArr,
        ];
    }

    // ── Dot-notation helpers ──────────────────────────────────────────────

    private function setNested(array &$array, string $key, mixed $value): void
    {
        $keys = explode('.', $key);
        $ref  = &$array;

        foreach ($keys as $k) {
            if (! isset($ref[$k]) || ! is_array($ref[$k])) {
                $ref[$k] = [];
            }
            $ref = &$ref[$k];
        }

        $ref = $value;
    }

    private function getNested(array $array, string $key, mixed $default = null): mixed
    {
        $keys = explode('.', $key);

        foreach ($keys as $k) {
            if (! is_array($array) || ! array_key_exists($k, $array)) {
                return $default;
            }
            $array = $array[$k];
        }

        return $array;
    }
}
