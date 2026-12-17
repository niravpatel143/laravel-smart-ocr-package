<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Workflow;

use LaravelSmartOCR\Tests\TestCase;
use LaravelSmartOCR\Workflow\Exceptions\WorkflowCycleException;
use LaravelSmartOCR\Workflow\Exceptions\WorkflowException;
use LaravelSmartOCR\Workflow\Nodes\AgentNode;
use LaravelSmartOCR\Workflow\Nodes\ClassifierNode;
use LaravelSmartOCR\Workflow\Nodes\ConditionNode;
use LaravelSmartOCR\Workflow\Nodes\InputNode;
use LaravelSmartOCR\Workflow\Nodes\OcrNode;
use LaravelSmartOCR\Workflow\Nodes\OutputNode;
use LaravelSmartOCR\Workflow\WorkflowBuilder;
use LaravelSmartOCR\Workflow\WorkflowDefinition;

class WorkflowBuilderTest extends TestCase
{
    public function test_builds_sequential_workflow_with_correct_node_order(): void
    {
        $def = (new WorkflowBuilder('test'))
            ->input()
            ->ocr()
            ->classify()
            ->output()
            ->build();

        $this->assertInstanceOf(WorkflowDefinition::class, $def);
        $this->assertSame('test', $def->name);
        $this->assertSame('input', $def->entryNode);

        $nodes = $def->nodes();
        $ids   = array_keys($nodes);
        $this->assertSame(['input', 'ocr', 'classify', 'output'], $ids);

        $this->assertSame('ocr',      $nodes['input']['next']);
        $this->assertSame('classify', $nodes['ocr']['next']);
        $this->assertSame('output',   $nodes['classify']['next']);
        $this->assertNull($nodes['output']['next']);
    }

    public function test_node_types_are_set_correctly(): void
    {
        $def = (new WorkflowBuilder('test'))
            ->input()
            ->ocr()
            ->build();

        $nodes = $def->nodes();
        $this->assertSame(InputNode::class, $nodes['input']['type']);
        $this->assertSame(OcrNode::class,   $nodes['ocr']['type']);
    }

    public function test_builds_conditional_workflow_with_branches(): void
    {
        $def = (new WorkflowBuilder('invoice'))
            ->input()
            ->ocr()
            ->condition('route')
                ->when(fn($ctx) => $ctx->get('classification.type') === 'invoice', 'invoice-output')
                ->otherwise('generic-output')
            ->end()
            ->output('invoice-output')
            ->output('generic-output')
            ->build();

        $this->assertTrue($def->hasNode('route'));
        $condNode = $def->node('route');
        $this->assertSame(ConditionNode::class, $condNode['type']);
        $this->assertCount(2, $condNode['config']['branches']);
    }

    public function test_detects_duplicate_node_ids(): void
    {
        $this->expectException(WorkflowException::class);
        $this->expectExceptionMessageMatches('/Duplicate node id/');

        (new WorkflowBuilder('test'))
            ->input()
            ->input();   // duplicate
    }

    public function test_cycle_detection_throws_workflow_cycle_exception(): void
    {
        $this->expectException(WorkflowCycleException::class);

        // Build manually to create a cycle: a -> b -> a
        $builder = new WorkflowBuilder('cyclic');
        $builder->input('a');
        $builder->ocr('b');

        $def = $builder->build();

        // Manually mutate to create a cycle (use reflection or build raw)
        // Instead, let's build using then() to create a back-edge
        // We can't easily do this through the builder, so test via WorkflowDefinition directly
        $cyclicDef = new WorkflowDefinition(
            name:      'cyclic',
            entryNode: 'a',
            nodes: [
                'a' => ['id' => 'a', 'type' => InputNode::class, 'config' => [], 'next' => 'b', 'branches' => null, 'on_failure' => 'fail', 'retry' => 0, 'timeout' => null],
                'b' => ['id' => 'b', 'type' => OcrNode::class,   'config' => [], 'next' => 'a', 'branches' => null, 'on_failure' => 'fail', 'retry' => 0, 'timeout' => null],
            ],
        );

        $cyclicDef->validate();
    }

    public function test_agent_sub_builder_returns_correct_config(): void
    {
        $def = (new WorkflowBuilder('test'))
            ->input()
            ->agent('process')
                ->expect('invoice')
                ->extract()
                ->validate(['total' => 'required|numeric'])
                ->checkDuplicates()
                ->using('claude')
                ->retry(2)
                ->timeout(60)
            ->end()
            ->output()
            ->build();

        $agentNode = $def->node('process');
        $this->assertSame(AgentNode::class, $agentNode['type']);
        $this->assertSame('invoice', $agentNode['config']['expect']);
        $this->assertTrue($agentNode['config']['extract']);
        $this->assertTrue($agentNode['config']['validate']);
        $this->assertSame(['total' => 'required|numeric'], $agentNode['config']['validate_rules']);
        $this->assertTrue($agentNode['config']['check_duplicates']);
        $this->assertSame('claude', $agentNode['config']['driver']);
        $this->assertSame(2, $agentNode['retry']);
        $this->assertSame(60, $agentNode['timeout']);
    }

    public function test_condition_sub_builder_sets_branches_correctly(): void
    {
        $condition1 = fn($ctx) => $ctx->get('type') === 'invoice';
        $condition2 = fn($ctx) => true;

        $def = (new WorkflowBuilder('test'))
            ->input()
            ->condition('branch')
                ->when($condition1, 'node-a')
                ->when($condition2, 'node-b')
            ->end()
            ->output('node-a')
            ->output('node-b')
            ->build();

        $condNode = $def->node('branch');
        $branches = $condNode['config']['branches'];
        $this->assertCount(2, $branches);
        $this->assertSame('node-a', $branches[0]['next']);
        $this->assertSame('node-b', $branches[1]['next']);
        $this->assertSame($condition1, $branches[0]['condition']);
    }

    public function test_then_overrides_next_pointer(): void
    {
        $def = (new WorkflowBuilder('test'))
            ->input()
            ->ocr()->then('classify')   // overrides implicit next
            ->classify()
            ->output()
            ->build();

        $nodes = $def->nodes();
        $this->assertSame('classify', $nodes['ocr']['next']);
    }

    public function test_build_returns_workflow_definition(): void
    {
        $def = (new WorkflowBuilder('my-workflow'))
            ->description('A test workflow')
            ->tags('invoice', 'ocr')
            ->input()
            ->build();

        $this->assertInstanceOf(WorkflowDefinition::class, $def);
        $this->assertSame('my-workflow', $def->name);
        $this->assertSame('A test workflow', $def->description);
        $this->assertContains('invoice', $def->tags);
        $this->assertContains('ocr', $def->tags);
    }

    public function test_build_throws_on_empty_workflow(): void
    {
        $this->expectException(WorkflowException::class);

        (new WorkflowBuilder('empty'))->build();
    }
}
