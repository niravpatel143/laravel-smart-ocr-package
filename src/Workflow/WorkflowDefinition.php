<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow;

use LaravelSmartOCR\Workflow\Exceptions\WorkflowCycleException;
use LaravelSmartOCR\Workflow\Exceptions\WorkflowException;

final class WorkflowDefinition
{
    /**
     * @param array<string, array> $nodes  nodeId => node definition array
     */
    public function __construct(
        public readonly string $name,
        public readonly string $entryNode,
        private readonly array $nodes,
        public readonly string $description = '',
        public readonly array  $tags        = [],
    ) {}

    // ── Accessors ─────────────────────────────────────────────────────────

    public function node(string $id): ?array
    {
        return $this->nodes[$id] ?? null;
    }

    public function nodes(): array
    {
        return $this->nodes;
    }

    public function hasNode(string $id): bool
    {
        return isset($this->nodes[$id]);
    }

    // ── Validation ────────────────────────────────────────────────────────

    /**
     * Validate the graph: entry node exists, all referenced next/branch nodes exist,
     * and no cycles exist via DFS.
     *
     * @throws WorkflowException
     * @throws WorkflowCycleException
     */
    public function validate(): void
    {
        if (! $this->hasNode($this->entryNode)) {
            throw new WorkflowException("Entry node '{$this->entryNode}' does not exist.");
        }

        // Check all referenced nodes exist
        foreach ($this->nodes as $id => $def) {
            if ($def['next'] !== null && ! $this->hasNode($def['next'])) {
                throw new WorkflowException("Node '{$id}' references non-existent next node '{$def['next']}'.");
            }
            foreach ($def['branches'] ?? [] as $branch) {
                if (isset($branch['next']) && ! $this->hasNode($branch['next'])) {
                    throw new WorkflowException("Node '{$id}' branch references non-existent node '{$branch['next']}'.");
                }
            }
            if (isset($def['on_failure']) && $def['on_failure'] !== 'skip' && $def['on_failure'] !== 'fail') {
                if (! $this->hasNode($def['on_failure'])) {
                    throw new WorkflowException("Node '{$id}' on_failure references non-existent node '{$def['on_failure']}'.");
                }
            }
        }

        // Cycle detection via DFS
        $visited  = [];
        $inStack  = [];
        $this->dfs($this->entryNode, $visited, $inStack);
    }

    private function dfs(string $nodeId, array &$visited, array &$inStack): void
    {
        if (isset($inStack[$nodeId])) {
            throw new WorkflowCycleException("Cycle detected at node '{$nodeId}'.");
        }
        if (isset($visited[$nodeId])) {
            return;
        }

        $visited[$nodeId] = true;
        $inStack[$nodeId] = true;

        $def = $this->nodes[$nodeId] ?? null;
        if ($def === null) {
            unset($inStack[$nodeId]);
            return;
        }

        // Follow next pointer
        if ($def['next'] !== null) {
            $this->dfs($def['next'], $visited, $inStack);
        }

        // Follow branch next pointers
        foreach ($def['branches'] ?? [] as $branch) {
            if (isset($branch['next'])) {
                $this->dfs($branch['next'], $visited, $inStack);
            }
        }

        unset($inStack[$nodeId]);
    }

    // ── Serialization ─────────────────────────────────────────────────────

    public function toArray(): array
    {
        $nodes = [];
        foreach ($this->nodes as $id => $def) {
            $serialized = $def;
            // Replace callables in branches with placeholder
            if (! empty($serialized['branches'])) {
                $serialized['branches'] = array_map(function (array $b): array {
                    if (isset($b['condition']) && is_callable($b['condition'])) {
                        $b['condition'] = ['callable'];
                    }
                    return $b;
                }, $serialized['branches']);
            }
            $nodes[$id] = $serialized;
        }

        return [
            'name'        => $this->name,
            'entry_node'  => $this->entryNode,
            'description' => $this->description,
            'tags'        => $this->tags,
            'nodes'       => $nodes,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self(
            name:        $data['name'],
            entryNode:   $data['entry_node'],
            nodes:       $data['nodes'] ?? [],
            description: $data['description'] ?? '',
            tags:        $data['tags'] ?? [],
        );
    }
}
