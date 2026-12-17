<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow;

use LaravelSmartOCR\Workflow\Exceptions\WorkflowException;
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

final class WorkflowBuilder
{
    /** @var array<string, array> */
    private array   $nodes       = [];
    private ?string $lastNodeId  = null;
    private string  $description = '';
    private array   $tags        = [];

    public function __construct(private readonly string $name) {}

    // ── Sequential node adders ────────────────────────────────────────────

    public function input(string $id = 'input', array $config = []): static
    {
        return $this->addNode($id, InputNode::class, $config);
    }

    public function ocr(string $id = 'ocr', array $config = []): static
    {
        return $this->addNode($id, OcrNode::class, $config);
    }

    public function classify(string $id = 'classify', array $config = []): static
    {
        return $this->addNode($id, ClassifierNode::class, $config);
    }

    public function extract(string $id = 'extract', array $config = []): static
    {
        return $this->addNode($id, ExtractNode::class, $config);
    }

    public function patternMatch(string $id = 'patterns', array $config = []): static
    {
        return $this->addNode($id, PatternMatcherNode::class, $config);
    }

    public function validate(string $id = 'validate', array $config = []): static
    {
        return $this->addNode($id, ValidationNode::class, $config);
    }

    public function duplicateCheck(string $id = 'dup-check', array $config = []): static
    {
        return $this->addNode($id, DuplicateCheckNode::class, $config);
    }

    public function humanReview(string $id = 'review', array $config = []): static
    {
        return $this->addNode($id, HumanReviewNode::class, $config);
    }

    public function transform(string $id, \Closure $fn, array $config = []): static
    {
        return $this->addNode($id, TransformNode::class, array_merge($config, ['fn' => $fn]));
    }

    public function output(string $id = 'output', array $config = []): static
    {
        return $this->addNode($id, OutputNode::class, $config);
    }

    public function fireEvent(string $id, string $eventClass, array $config = []): static
    {
        return $this->addNode($id, EventNode::class, array_merge($config, ['event_class' => $eventClass]));
    }

    public function custom(string $id, string|\Closure $handler, array $config = []): static
    {
        return $this->addNode($id, CustomNode::class, array_merge($config, ['handler' => $handler]));
    }

    public function then(string $nextId): static
    {
        if ($this->lastNodeId === null) {
            throw new WorkflowException('Cannot call then() before adding any nodes.');
        }
        $this->nodes[$this->lastNodeId]['next'] = $nextId;
        return $this;
    }

    public function description(string $text): static
    {
        $this->description = $text;
        return $this;
    }

    public function tags(string ...$tags): static
    {
        $this->tags = array_merge($this->tags, $tags);
        return $this;
    }

    // ── Sub-builders ──────────────────────────────────────────────────────

    public function agent(string $id = 'agent', array $config = []): AgentNodeBuilder
    {
        return new AgentNodeBuilder($this, $id, $config);
    }

    public function condition(string $id = 'condition'): ConditionBuilder
    {
        return new ConditionBuilder($this, $id);
    }

    // ── Called by sub-builders to register completed nodes ────────────────

    public function addAgentNode(string $id, array $config): static
    {
        $onFailure = $config['_on_failure'] ?? null;
        $retry     = $config['_retry']      ?? 0;
        $timeout   = $config['_timeout']    ?? null;

        // Remove internal keys before passing to node config
        unset($config['_on_failure'], $config['_retry'], $config['_timeout']);

        return $this->addNode($id, AgentNode::class, $config, $onFailure, $retry, $timeout);
    }

    public function addConditionNode(string $id, array $branches): static
    {
        return $this->addNode($id, ConditionNode::class, ['branches' => $branches]);
    }

    // ── Build ─────────────────────────────────────────────────────────────

    public function build(): WorkflowDefinition
    {
        if (empty($this->nodes)) {
            throw new WorkflowException("Workflow '{$this->name}' has no nodes.");
        }

        $entryNode  = array_key_first($this->nodes);
        $definition = new WorkflowDefinition(
            name:        $this->name,
            entryNode:   $entryNode,
            nodes:       $this->nodes,
            description: $this->description,
            tags:        $this->tags,
        );

        $definition->validate();

        return $definition;
    }

    // ── Internal ──────────────────────────────────────────────────────────

    private function addNode(
        string  $id,
        string  $typeClass,
        array   $config,
        ?string $onFailure = null,
        int     $retry     = 0,
        ?int    $timeout   = null,
    ): static {
        if (isset($this->nodes[$id])) {
            throw new WorkflowException("Duplicate node id '{$id}' in workflow '{$this->name}'.");
        }

        // Link previous node to this one
        if ($this->lastNodeId !== null && $this->nodes[$this->lastNodeId]['next'] === null) {
            $this->nodes[$this->lastNodeId]['next'] = $id;
        }

        $this->nodes[$id] = [
            'id'         => $id,
            'type'       => $typeClass,
            'config'     => $config,
            'next'       => null,   // will be set when next node is added
            'branches'   => null,
            'on_failure' => $onFailure ?? 'fail',
            'retry'      => $retry,
            'timeout'    => $timeout,
        ];

        $this->lastNodeId = $id;

        return $this;
    }
}
