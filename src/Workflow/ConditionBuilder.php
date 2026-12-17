<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow;

final class ConditionBuilder
{
    /** @var array<array{condition: \Closure, next: string}> */
    private array $branches = [];

    public function __construct(
        private readonly WorkflowBuilder $parent,
        private readonly string          $id,
    ) {}

    public function when(\Closure $condition, string $nextNode): static
    {
        $this->branches[] = ['condition' => $condition, 'next' => $nextNode];
        return $this;
    }

    public function otherwise(string $nextNode): static
    {
        // "otherwise" is just an always-true condition at the end
        $this->branches[] = ['condition' => fn() => true, 'next' => $nextNode];
        return $this;
    }

    public function end(): WorkflowBuilder
    {
        return $this->parent->addConditionNode($this->id, $this->branches);
    }
}
