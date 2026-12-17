<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow;

use LaravelSmartOCR\Workflow\Exceptions\WorkflowException;

final class WorkflowRegistry
{
    /** @var array<string, WorkflowDefinition> */
    private array $definitions = [];

    public function __construct(private readonly WorkflowExecutor $executor) {}

    public function register(WorkflowDefinition $definition): void
    {
        $this->definitions[$definition->name] = $definition;
    }

    public function get(string $name): WorkflowDefinition
    {
        if (! isset($this->definitions[$name])) {
            throw new WorkflowException("No workflow registered with name '{$name}'.");
        }

        return $this->definitions[$name];
    }

    public function has(string $name): bool
    {
        return isset($this->definitions[$name]);
    }

    public function all(): array
    {
        return $this->definitions;
    }

    public function run(string $name, mixed $file, array $inputs = []): WorkflowResult
    {
        $definition = $this->get($name);

        $filePath = is_string($file) ? $file : (
            $file instanceof \SplFileInfo ? $file->getPathname() : (string) $file
        );

        $context = WorkflowContext::withFile($filePath, $inputs);

        return $this->executor->run($definition, $context);
    }
}
