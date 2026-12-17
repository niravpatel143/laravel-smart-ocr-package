<?php declare(strict_types=1);

namespace LaravelSmartOCR\Workflow;

use LaravelSmartOCR\Workflow\Nodes\AgentNode;

final class AgentNodeBuilder
{
    private array $config = [];

    public function __construct(
        private readonly WorkflowBuilder $parent,
        private readonly string          $id,
        array                            $config = [],
    ) {
        $this->config = $config;
    }

    public function useTrainedAgent(string $name): static
    {
        $this->config['trained_agent'] = $name;
        return $this;
    }

    public function extract(bool $flag = true): static
    {
        $this->config['extract'] = $flag;
        return $this;
    }

    public function validate(array|bool $rules = true): static
    {
        $this->config['validate'] = true;
        if (is_array($rules)) {
            $this->config['validate_rules'] = $rules;
        }
        return $this;
    }

    public function expect(string $type): static
    {
        $this->config['expect'] = $type;
        return $this;
    }

    public function checkDuplicates(bool $flag = true): static
    {
        $this->config['check_duplicates'] = $flag;
        return $this;
    }

    public function using(string $driver): static
    {
        $this->config['driver'] = $driver;
        return $this;
    }

    public function prefer(array $drivers): static
    {
        $this->config['prefer_drivers'] = $drivers;
        return $this;
    }

    public function autoFlag(bool $flag = true): static
    {
        $this->config['auto_flag'] = $flag;
        return $this;
    }

    public function onFailure(string $behavior): static
    {
        $this->config['_on_failure'] = $behavior;
        return $this;
    }

    public function retry(int $times): static
    {
        $this->config['_retry'] = $times;
        return $this;
    }

    public function timeout(int $seconds): static
    {
        $this->config['_timeout'] = $seconds;
        return $this;
    }

    public function end(): WorkflowBuilder
    {
        return $this->parent->addAgentNode($this->id, $this->config);
    }
}
