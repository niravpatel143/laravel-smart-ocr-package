<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Workflow;

use LaravelSmartOCR\Tests\TestCase;
use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\Exceptions\WorkflowTimeoutException;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\Nodes\ConditionNode;
use LaravelSmartOCR\Workflow\Nodes\InputNode;
use LaravelSmartOCR\Workflow\WorkflowBuilder;
use LaravelSmartOCR\Workflow\WorkflowContext;
use LaravelSmartOCR\Workflow\WorkflowDefinition;
use LaravelSmartOCR\Workflow\WorkflowExecutor;
use LaravelSmartOCR\Workflow\WorkflowResult;

class WorkflowExecutorTest extends TestCase
{
    private WorkflowExecutor $executor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->executor = new WorkflowExecutor($this->app);
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        config()->set('smart-ocr.workflow.max_steps', 50);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /**
     * Build a minimal WorkflowDefinition from a node map.
     */
    private function makeDefinition(string $name, string $entry, array $nodeMap): WorkflowDefinition
    {
        return new WorkflowDefinition($name, $entry, $nodeMap);
    }

    /**
     * Create a node definition using a custom WorkflowNode instance stored in config.
     */
    private function customNodeDef(string $id, WorkflowNode $node, ?string $next = null, string $onFailure = 'fail', int $retry = 0): array
    {
        // We'll use CustomNode type with a closure handler
        return [
            'id'         => $id,
            'type'       => \LaravelSmartOCR\Workflow\Nodes\CustomNode::class,
            'config'     => ['handler' => fn($ctx) => $node->execute($ctx)],
            'next'       => $next,
            'branches'   => null,
            'on_failure' => $onFailure,
            'retry'      => $retry,
            'timeout'    => null,
        ];
    }

    // ── Tests ─────────────────────────────────────────────────────────────

    public function test_executes_sequential_nodes_in_order(): void
    {
        $executed = [];

        $nodeA = new class($executed, 'A') implements WorkflowNode {
            public function __construct(private array &$log, private string $name) {}
            public function execute(WorkflowContext $ctx): NodeResult {
                $this->log[] = $this->name;
                return NodeResult::completed($this->name);
            }
        };

        $nodeB = new class($executed, 'B') implements WorkflowNode {
            public function __construct(private array &$log, private string $name) {}
            public function execute(WorkflowContext $ctx): NodeResult {
                $this->log[] = $this->name;
                return NodeResult::completed($this->name);
            }
        };

        $def = $this->makeDefinition('seq', 'a', [
            'a' => $this->customNodeDef('a', $nodeA, 'b'),
            'b' => $this->customNodeDef('b', $nodeB, null),
        ]);

        $ctx    = WorkflowContext::withFile('/tmp/test.pdf');
        $result = $this->executor->run($def, $ctx);

        $this->assertTrue($result->isCompleted());
        $this->assertSame(['A', 'B'], $executed);
    }

    public function test_passes_data_between_nodes_via_context(): void
    {
        $setter = new class implements WorkflowNode {
            public function execute(WorkflowContext $ctx): NodeResult {
                return NodeResult::completed('setter', ['shared' => ['value' => 'hello']]);
            }
        };

        $checker = new class implements WorkflowNode {
            public ?string $received = null;
            public function execute(WorkflowContext $ctx): NodeResult {
                $this->received = $ctx->get('shared.value');
                return NodeResult::completed('checker');
            }
        };

        $def = $this->makeDefinition('data-pass', 'setter', [
            'setter'  => $this->customNodeDef('setter', $setter, 'checker'),
            'checker' => $this->customNodeDef('checker', $checker, null),
        ]);

        $ctx = WorkflowContext::withFile('/tmp/test.pdf');
        $this->executor->run($def, $ctx);

        $this->assertSame('hello', $checker->received);
    }

    public function test_handles_condition_node_branching_takes_correct_branch(): void
    {
        $result = null;

        $termA = new class($result, 'branch-a') implements WorkflowNode {
            public function __construct(private mixed &$res, private string $n) {}
            public function execute(WorkflowContext $ctx): NodeResult {
                $this->res = $this->n;
                return NodeResult::completed($this->n);
            }
        };

        $termB = new class($result, 'branch-b') implements WorkflowNode {
            public function __construct(private mixed &$res, private string $n) {}
            public function execute(WorkflowContext $ctx): NodeResult {
                $this->res = $this->n;
                return NodeResult::completed($this->n);
            }
        };

        // Build condition manually
        $conditionNode = new ConditionNode('cond', [
            'branches' => [
                ['condition' => fn($ctx) => $ctx->get('type') === 'invoice', 'next' => 'a'],
                ['condition' => fn($ctx) => true,                            'next' => 'b'],
            ],
        ]);

        $def = $this->makeDefinition('branching', 'cond', [
            'cond' => [
                'id'         => 'cond',
                'type'       => ConditionNode::class,
                'config'     => [
                    'branches' => [
                        ['condition' => fn($ctx) => $ctx->get('type') === 'invoice', 'next' => 'a'],
                        ['condition' => fn($ctx) => true,                            'next' => 'b'],
                    ],
                ],
                'next'       => null,
                'branches'   => null,
                'on_failure' => 'fail',
                'retry'      => 0,
                'timeout'    => null,
            ],
            'a' => $this->customNodeDef('a', $termA, null),
            'b' => $this->customNodeDef('b', $termB, null),
        ]);

        $ctx = WorkflowContext::withFile('/tmp/test.pdf');
        $ctx->set('type', 'invoice');
        $this->executor->run($def, $ctx);

        $this->assertSame('branch-a', $result);
    }

    public function test_handles_node_failure_with_on_failure_skip(): void
    {
        $failNode = new class implements WorkflowNode {
            public function execute(WorkflowContext $ctx): NodeResult {
                return NodeResult::failed('fail-node', 'deliberate failure');
            }
        };

        $afterNode = new class implements WorkflowNode {
            public bool $ran = false;
            public function execute(WorkflowContext $ctx): NodeResult {
                $this->ran = true;
                return NodeResult::completed('after');
            }
        };

        $def = $this->makeDefinition('skip-test', 'fail-node', [
            'fail-node' => [
                'id'         => 'fail-node',
                'type'       => \LaravelSmartOCR\Workflow\Nodes\CustomNode::class,
                'config'     => ['handler' => fn($ctx) => $failNode->execute($ctx)],
                'next'       => 'after',
                'branches'   => null,
                'on_failure' => 'skip',
                'retry'      => 0,
                'timeout'    => null,
            ],
            'after' => $this->customNodeDef('after', $afterNode, null),
        ]);

        $ctx    = WorkflowContext::withFile('/tmp/test.pdf');
        $result = $this->executor->run($def, $ctx);

        $this->assertTrue($result->isCompleted());
        $this->assertTrue($afterNode->ran);
    }

    public function test_handles_node_failure_with_on_failure_fail_default(): void
    {
        $failNode = new class implements WorkflowNode {
            public function execute(WorkflowContext $ctx): NodeResult {
                return NodeResult::failed('fail-node', 'deliberate failure');
            }
        };

        $afterNode = new class implements WorkflowNode {
            public bool $ran = false;
            public function execute(WorkflowContext $ctx): NodeResult {
                $this->ran = true;
                return NodeResult::completed('after');
            }
        };

        $def = $this->makeDefinition('fail-test', 'fail-node', [
            'fail-node' => [
                'id'         => 'fail-node',
                'type'       => \LaravelSmartOCR\Workflow\Nodes\CustomNode::class,
                'config'     => ['handler' => fn($ctx) => $failNode->execute($ctx)],
                'next'       => 'after',
                'branches'   => null,
                'on_failure' => 'fail',
                'retry'      => 0,
                'timeout'    => null,
            ],
            'after' => $this->customNodeDef('after', $afterNode, null),
        ]);

        $ctx    = WorkflowContext::withFile('/tmp/test.pdf');
        $result = $this->executor->run($def, $ctx);

        $this->assertTrue($result->isFailed());
        $this->assertFalse($afterNode->ran);
        $this->assertSame('fail-node', $result->failedAt);
    }

    public function test_retries_node_up_to_retry_count(): void
    {
        $attempts = 0;

        $flakyNode = new class($attempts) implements WorkflowNode {
            public function __construct(private int &$count) {}
            public function execute(WorkflowContext $ctx): NodeResult {
                $this->count++;
                if ($this->count < 3) {
                    throw new \RuntimeException("Not yet");
                }
                return NodeResult::completed('flaky');
            }
        };

        $def = $this->makeDefinition('retry-test', 'flaky', [
            'flaky' => [
                'id'         => 'flaky',
                'type'       => \LaravelSmartOCR\Workflow\Nodes\CustomNode::class,
                'config'     => ['handler' => fn($ctx) => $flakyNode->execute($ctx)],
                'next'       => null,
                'branches'   => null,
                'on_failure' => 'fail',
                'retry'      => 3,
                'timeout'    => null,
            ],
        ]);

        $ctx    = WorkflowContext::withFile('/tmp/test.pdf');
        $result = $this->executor->run($def, $ctx);

        $this->assertTrue($result->isCompleted());
        $this->assertSame(3, $attempts);
    }

    public function test_enforces_max_steps_limit(): void
    {
        $this->expectException(WorkflowTimeoutException::class);

        config()->set('smart-ocr.workflow.max_steps', 3);

        // Build a 5-node chain
        $noopNode = new class implements WorkflowNode {
            public function execute(WorkflowContext $ctx): NodeResult {
                return NodeResult::completed('noop');
            }
        };

        $def = $this->makeDefinition('long', 'n1', [
            'n1' => $this->customNodeDef('n1', $noopNode, 'n2'),
            'n2' => $this->customNodeDef('n2', $noopNode, 'n3'),
            'n3' => $this->customNodeDef('n3', $noopNode, 'n4'),
            'n4' => $this->customNodeDef('n4', $noopNode, 'n5'),
            'n5' => $this->customNodeDef('n5', $noopNode, null),
        ]);

        $ctx = WorkflowContext::withFile('/tmp/test.pdf');
        $this->executor->run($def, $ctx);
    }

    public function test_workflow_with_no_input_file_fails_at_input_node(): void
    {
        $def = (new WorkflowBuilder('no-file'))
            ->input('input', ['validate_exists' => false])
            ->output()
            ->build();

        // Context with no file path
        $ctx = WorkflowContext::fromArray(['data' => [], 'errors' => [], 'retry_counts' => [], 'node_outputs' => []]);

        $result = $this->executor->run($def, $ctx);

        $this->assertTrue($result->isFailed());
        $this->assertSame('input', $result->failedAt);
    }
}
