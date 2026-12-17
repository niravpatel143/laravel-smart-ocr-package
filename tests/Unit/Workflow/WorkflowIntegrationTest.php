<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Workflow;

use Illuminate\Support\Facades\Queue;
use LaravelSmartOCR\Facades\SmartOCR;
use LaravelSmartOCR\Tests\TestCase;
use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\Jobs\ProcessWorkflowJob;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\WorkflowBuilder;
use LaravelSmartOCR\Workflow\WorkflowContext;
use LaravelSmartOCR\Workflow\WorkflowExecutor;
use LaravelSmartOCR\Workflow\WorkflowRegistry;
use LaravelSmartOCR\Workflow\WorkflowResult;

class WorkflowIntegrationTest extends TestCase
{
    private WorkflowRegistry $registry;
    private WorkflowExecutor $executor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->executor = new WorkflowExecutor($this->app);
        $this->registry = new WorkflowRegistry($this->executor);
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        config()->set('smart-ocr.workflow.max_steps', 50);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function makeStubNode(string $key, mixed $value, bool $needsReview = false): WorkflowNode
    {
        return new class($key, $value, $needsReview) implements WorkflowNode {
            public function __construct(
                private string $key,
                private mixed  $value,
                private bool   $nr,
            ) {}

            public function execute(WorkflowContext $ctx): NodeResult
            {
                $nodeId = 'stub-' . str_replace('.', '-', $this->key);
                $output = [];
                $this->setNested($output, $this->key, $this->value);

                if ($this->nr) {
                    return NodeResult::needsReview($nodeId, $output);
                }

                return NodeResult::completed($nodeId, $output);
            }

            private function setNested(array &$arr, string $key, mixed $value): void
            {
                $keys = explode('.', $key);
                $ref = &$arr;
                foreach ($keys as $k) {
                    if (!isset($ref[$k]) || !is_array($ref[$k])) $ref[$k] = [];
                    $ref = &$ref[$k];
                }
                $ref = $value;
            }
        };
    }

    private function customNodeDef(string $id, WorkflowNode $node, ?string $next = null): array
    {
        return [
            'id'         => $id,
            'type'       => \LaravelSmartOCR\Workflow\Nodes\CustomNode::class,
            'config'     => ['handler' => fn($ctx) => $node->execute($ctx)],
            'next'       => $next,
            'branches'   => null,
            'on_failure' => 'fail',
            'retry'      => 0,
            'timeout'    => null,
        ];
    }

    // ── Tests ─────────────────────────────────────────────────────────────

    public function test_full_pipeline_input_ocr_classify_output(): void
    {
        $invoiceText = "INVOICE #: INV-001\nBill To: John\nSubtotal: $500\nDue Date: 2024-01-15\nTotal: $550";

        // Build a workflow using stub nodes that inject OCR text and classification
        $ocrStub     = $this->makeStubNode('ocr.text', $invoiceText);
        $classifyStub= $this->makeStubNode('classification.type', 'invoice');

        $def = new \LaravelSmartOCR\Workflow\WorkflowDefinition(
            name:      'invoice-pipeline',
            entryNode: 'input',
            nodes: [
                'input'    => [
                    'id' => 'input', 'type' => \LaravelSmartOCR\Workflow\Nodes\InputNode::class,
                    'config' => [], 'next' => 'ocr', 'branches' => null, 'on_failure' => 'fail', 'retry' => 0, 'timeout' => null,
                ],
                'ocr'      => $this->customNodeDef('ocr', $ocrStub, 'classify'),
                'classify' => $this->customNodeDef('classify', $classifyStub, 'output'),
                'output'   => [
                    'id' => 'output', 'type' => \LaravelSmartOCR\Workflow\Nodes\OutputNode::class,
                    'config' => [], 'next' => null, 'branches' => null, 'on_failure' => 'fail', 'retry' => 0, 'timeout' => null,
                ],
            ],
        );

        $ctx    = WorkflowContext::withFile('/tmp/test.pdf');
        $result = $this->executor->run($def, $ctx);

        $this->assertTrue($result->isCompleted());
        $this->assertSame('invoice', $result->get('classification.type'));
        $this->assertStringContainsString('INV-001', $result->get('ocr.text'));
    }

    public function test_workflow_with_condition_routes_correctly(): void
    {
        $invoiceText  = "INVOICE #: INV-001 Bill To: John Invoice Number Due Date Subtotal";
        $invoiceBranch = null;
        $otherBranch   = null;

        $branchInvoice = new class($invoiceBranch) implements WorkflowNode {
            public function __construct(private mixed &$res) {}
            public function execute(WorkflowContext $ctx): NodeResult {
                $this->res = 'invoice-path';
                return NodeResult::completed('invoice-output');
            }
        };

        $branchOther = new class($otherBranch) implements WorkflowNode {
            public function __construct(private mixed &$res) {}
            public function execute(WorkflowContext $ctx): NodeResult {
                $this->res = 'other-path';
                return NodeResult::completed('other-output');
            }
        };

        $ocrStub = $this->makeStubNode('ocr.text', $invoiceText);
        $classifyStub = $this->makeStubNode('classification.type', 'invoice');

        $def = new \LaravelSmartOCR\Workflow\WorkflowDefinition(
            name:      'conditional',
            entryNode: 'ocr',
            nodes: [
                'ocr'      => $this->customNodeDef('ocr', $ocrStub, 'classify'),
                'classify' => $this->customNodeDef('classify', $classifyStub, 'condition'),
                'condition' => [
                    'id' => 'condition',
                    'type' => \LaravelSmartOCR\Workflow\Nodes\ConditionNode::class,
                    'config' => [
                        'branches' => [
                            ['condition' => fn($ctx) => $ctx->get('classification.type') === 'invoice', 'next' => 'invoice-output'],
                            ['condition' => fn($ctx) => true, 'next' => 'other-output'],
                        ],
                    ],
                    'next' => null, 'branches' => null, 'on_failure' => 'fail', 'retry' => 0, 'timeout' => null,
                ],
                'invoice-output' => $this->customNodeDef('invoice-output', $branchInvoice, null),
                'other-output'   => $this->customNodeDef('other-output', $branchOther, null),
            ],
        );

        $ctx    = WorkflowContext::withFile('/tmp/test.pdf');
        $result = $this->executor->run($def, $ctx);

        $this->assertTrue($result->isCompleted());
        $this->assertSame('invoice-path', $invoiceBranch);
        $this->assertNull($otherBranch);
    }

    public function test_queued_workflow_job_dispatches(): void
    {
        Queue::fake();

        // Register a minimal workflow
        $def = (new WorkflowBuilder('queued-workflow'))
            ->input()
            ->output()
            ->build();

        $this->registry->register($def);

        ProcessWorkflowJob::dispatch('queued-workflow', '/tmp/test.pdf');

        Queue::assertPushed(ProcessWorkflowJob::class, function ($job) {
            return $job->workflowName === 'queued-workflow'
                && $job->filePath === '/tmp/test.pdf';
        });
    }

    public function test_workflow_with_human_review_node_returns_needs_review(): void
    {
        $reviewStub = $this->makeStubNode('agent_result.status', 'needs_review', true);

        $def = new \LaravelSmartOCR\Workflow\WorkflowDefinition(
            name:      'review-workflow',
            entryNode: 'input',
            nodes: [
                'input' => [
                    'id' => 'input', 'type' => \LaravelSmartOCR\Workflow\Nodes\InputNode::class,
                    'config' => [], 'next' => 'agent', 'branches' => null, 'on_failure' => 'fail', 'retry' => 0, 'timeout' => null,
                ],
                'agent' => $this->customNodeDef('agent', $reviewStub, 'review'),
                'review' => [
                    'id' => 'review', 'type' => \LaravelSmartOCR\Workflow\Nodes\HumanReviewNode::class,
                    'config' => ['flag_on' => 'needs_review'],
                    'next' => null, 'branches' => null, 'on_failure' => 'fail', 'retry' => 0, 'timeout' => null,
                ],
            ],
        );

        $ctx    = WorkflowContext::withFile('/tmp/test.pdf');
        $result = $this->executor->run($def, $ctx);

        $this->assertTrue($result->needsReview());
        $this->assertNotNull($result->nodeResult('review'));
        $this->assertTrue($result->nodeResult('review')->needsHumanReview());
    }

    public function test_workflow_registry_run_method(): void
    {
        $def = (new WorkflowBuilder('registry-test'))
            ->input()
            ->output()
            ->build();

        $this->registry->register($def);

        // Create a temp file
        $tmpFile = tempnam(sys_get_temp_dir(), 'wf_test_');
        file_put_contents($tmpFile, 'test content');

        try {
            $result = $this->registry->run('registry-test', $tmpFile);
            $this->assertInstanceOf(WorkflowResult::class, $result);
            $this->assertTrue($result->isCompleted());
        } finally {
            @unlink($tmpFile);
        }
    }

    public function test_workflow_facade_workflow_method_returns_builder(): void
    {
        $builder = SmartOCR::workflow('test-wf');
        $this->assertInstanceOf(WorkflowBuilder::class, $builder);
    }

    public function test_workflow_context_dot_notation(): void
    {
        $ctx = WorkflowContext::withFile('/tmp/test.pdf');
        $ctx->set('agent_result.data.invoice_number', 'INV-001');
        $ctx->set('agent_result.data.total', 100.0);

        $this->assertSame('INV-001', $ctx->get('agent_result.data.invoice_number'));
        $this->assertSame(100.0, $ctx->get('agent_result.data.total'));
        $this->assertNull($ctx->get('agent_result.data.missing'));
        $this->assertSame('default', $ctx->get('agent_result.data.missing', 'default'));
    }

    public function test_workflow_context_serialization(): void
    {
        $ctx = WorkflowContext::withFile('/tmp/test.pdf');
        $ctx->set('ocr.text', 'Invoice content');
        $ctx->addError('Something went wrong', 'ocr');
        $ctx->incrementRetry('ocr');

        $arr     = $ctx->toArray();
        $restored = WorkflowContext::fromArray($arr);

        $this->assertSame('Invoice content', $restored->get('ocr.text'));
        $this->assertSame('/tmp/test.pdf', $restored->get('input.file_path'));
        $this->assertTrue($restored->hasErrors());
        $this->assertSame(1, $restored->getRetryCount('ocr'));
    }

    public function test_workflow_definition_serialization(): void
    {
        $def = (new WorkflowBuilder('serialize-test'))
            ->input()
            ->ocr()
            ->output()
            ->build();

        $arr      = $def->toArray();
        $restored = \LaravelSmartOCR\Workflow\WorkflowDefinition::fromArray($arr);

        $this->assertSame('serialize-test', $restored->name);
        $this->assertSame('input', $restored->entryNode);
        $this->assertTrue($restored->hasNode('ocr'));
        $this->assertTrue($restored->hasNode('output'));
    }
}
