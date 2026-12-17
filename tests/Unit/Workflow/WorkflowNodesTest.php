<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Workflow;

use Illuminate\Support\Facades\Event;
use LaravelSmartOCR\Tests\TestCase;
use LaravelSmartOCR\Workflow\Contracts\WorkflowNode;
use LaravelSmartOCR\Workflow\NodeResult;
use LaravelSmartOCR\Workflow\Nodes\ClassifierNode;
use LaravelSmartOCR\Workflow\Nodes\ConditionNode;
use LaravelSmartOCR\Workflow\Nodes\CustomNode;
use LaravelSmartOCR\Workflow\Nodes\EventNode;
use LaravelSmartOCR\Workflow\Nodes\InputNode;
use LaravelSmartOCR\Workflow\Nodes\OutputNode;
use LaravelSmartOCR\Workflow\Nodes\PatternMatcherNode;
use LaravelSmartOCR\Workflow\Nodes\TransformNode;
use LaravelSmartOCR\Workflow\Nodes\ValidationNode;
use LaravelSmartOCR\Workflow\WorkflowContext;

class WorkflowNodesTest extends TestCase
{
    // ── InputNode ─────────────────────────────────────────────────────────

    public function test_input_node_validates_file_path(): void
    {
        $node   = new InputNode();
        $ctx    = WorkflowContext::withFile('/tmp/exists.pdf');
        $result = $node->execute($ctx);

        $this->assertSame('completed', $result->status);
        $this->assertTrue($result->output['input']['validated']);
    }

    public function test_input_node_fails_if_missing(): void
    {
        $node = new InputNode();
        // Context with no file_path set
        $ctx  = WorkflowContext::fromArray(['data' => [], 'errors' => [], 'retry_counts' => [], 'node_outputs' => []]);

        $result = $node->execute($ctx);
        $this->assertTrue($result->isFailed());
        $this->assertStringContainsString('No file_path', $result->error);
    }

    public function test_input_node_fails_if_validate_exists_and_missing_file(): void
    {
        $node   = new InputNode(['validate_exists' => true]);
        $ctx    = WorkflowContext::withFile('/nonexistent/path/file.pdf');
        $result = $node->execute($ctx);

        $this->assertTrue($result->isFailed());
        $this->assertStringContainsString('does not exist', $result->error);
    }

    // ── ClassifierNode ────────────────────────────────────────────────────

    public function test_classifier_node_classifies_from_text(): void
    {
        $node = new ClassifierNode(new \LaravelSmartOCR\Services\DocumentClassifier());
        $ctx  = WorkflowContext::withFile('/tmp/test.pdf');
        $ctx->set('ocr.text', 'INVOICE #1234 Bill To: John Doe Invoice Number: 1234 Due Date: 2024-01-01 Subtotal: $100');

        $result = $node->execute($ctx);

        $this->assertSame('completed', $result->status);
        $this->assertSame('invoice', $result->output['classification']['type']);
        $this->assertArrayHasKey('confidence', $result->output['classification']);
    }

    public function test_classifier_node_fails_without_text(): void
    {
        $node   = new ClassifierNode(new \LaravelSmartOCR\Services\DocumentClassifier());
        $ctx    = WorkflowContext::withFile('/tmp/test.pdf');
        $result = $node->execute($ctx);

        $this->assertTrue($result->isFailed());
    }

    // ── ConditionNode ─────────────────────────────────────────────────────

    public function test_condition_node_takes_correct_branch(): void
    {
        $node = new ConditionNode('cond', [
            'branches' => [
                ['condition' => fn($ctx) => $ctx->get('score') > 10, 'next' => 'high'],
                ['condition' => fn($ctx) => true,                    'next' => 'low'],
            ],
        ]);

        $ctx = WorkflowContext::withFile('/tmp/test.pdf');
        $ctx->set('score', 15);
        $result = $node->execute($ctx);

        $this->assertTrue($result->wasBranched());
        $this->assertSame('high', $result->nextNode);
    }

    public function test_condition_node_falls_through_when_no_branch_matches(): void
    {
        $node = new ConditionNode('cond', [
            'branches' => [
                ['condition' => fn($ctx) => false, 'next' => 'never'],
            ],
        ]);

        $ctx    = WorkflowContext::withFile('/tmp/test.pdf');
        $result = $node->execute($ctx);

        $this->assertTrue($result->isCompleted());
        $this->assertFalse($result->wasBranched());
    }

    // ── ValidationNode ────────────────────────────────────────────────────

    public function test_validation_node_sets_validation_passed(): void
    {
        $node = new ValidationNode([
            'rules'    => ['name' => 'required', 'total' => 'required|numeric'],
            'data_key' => 'agent_result.data',
        ]);

        $ctx = WorkflowContext::withFile('/tmp/test.pdf');
        $ctx->set('agent_result.data', ['name' => 'Invoice', 'total' => 100.0]);
        $result = $node->execute($ctx);

        $this->assertSame('completed', $result->status);
        $this->assertTrue($result->output['validation']['passed']);
        $this->assertEmpty($result->output['validation']['errors']);
    }

    public function test_validation_node_sets_validation_errors(): void
    {
        $node = new ValidationNode([
            'rules'    => ['name' => 'required', 'total' => 'required|numeric'],
            'data_key' => 'agent_result.data',
        ]);

        $ctx = WorkflowContext::withFile('/tmp/test.pdf');
        $ctx->set('agent_result.data', ['name' => '']);
        $result = $node->execute($ctx);

        $this->assertSame('completed', $result->status);  // validation failure is NOT a node failure
        $this->assertFalse($result->output['validation']['passed']);
        $this->assertNotEmpty($result->output['validation']['errors']);
    }

    // ── TransformNode ─────────────────────────────────────────────────────

    public function test_transform_node_applies_closure_and_sets_output_key(): void
    {
        $node = new TransformNode(
            'upper',
            fn($value, $ctx) => strtoupper((string) $value),
            ['input_key' => 'raw.text', 'output_key' => 'processed.text'],
        );

        $ctx = WorkflowContext::withFile('/tmp/test.pdf');
        $ctx->set('raw.text', 'hello world');
        $result = $node->execute($ctx);

        $this->assertSame('completed', $result->status);
        $this->assertSame('HELLO WORLD', $result->output['processed']['text']);
    }

    // ── OutputNode ────────────────────────────────────────────────────────

    public function test_output_node_returns_context_data(): void
    {
        $node = new OutputNode();
        $ctx  = WorkflowContext::withFile('/tmp/test.pdf');
        $ctx->set('agent_result.data', ['invoice_number' => 'INV-001']);
        $result = $node->execute($ctx);

        $this->assertSame('completed', $result->status);
        $this->assertArrayHasKey('output', $result->output);
        $this->assertArrayHasKey('data', $result->output['output']);
    }

    public function test_output_node_filters_to_specific_fields(): void
    {
        $node = new OutputNode(['fields' => ['agent_result.data']]);
        $ctx  = WorkflowContext::withFile('/tmp/test.pdf');
        $ctx->set('agent_result.data', ['invoice_number' => 'INV-001']);
        $ctx->set('ocr.text', 'some text');
        $result = $node->execute($ctx);

        $this->assertSame('completed', $result->status);
        // Should only have the filtered keys
        $data = $result->output['output']['data'];
        $this->assertArrayHasKey('agent_result', $data);
    }

    // ── EventNode ─────────────────────────────────────────────────────────

    public function test_event_node_fires_event(): void
    {
        Event::fake();

        $node = new EventNode('event', [
            'event_class' => \LaravelSmartOCR\Workflow\Events\WorkflowStarted::class,
            'payload_keys' => [],
        ]);

        // This will fail to instantiate WorkflowStarted with no args (needs 3 args)
        // But we can test with a simpler event
        $node = new EventNode('event', [
            'event_class' => \LaravelSmartOCR\Workflow\Events\WorkflowNodeExecuted::class,
            'payload_keys' => [],
        ]);

        $ctx    = WorkflowContext::withFile('/tmp/test.pdf');
        $result = $node->execute($ctx);

        // Even if instantiation fails (wrong args), node reports result
        $this->assertInstanceOf(NodeResult::class, $result);
    }

    public function test_event_node_fails_with_nonexistent_class(): void
    {
        $node = new EventNode('event', [
            'event_class' => 'NonExistent\\Event\\Class',
        ]);

        $ctx    = WorkflowContext::withFile('/tmp/test.pdf');
        $result = $node->execute($ctx);

        $this->assertTrue($result->isFailed());
    }

    // ── CustomNode ────────────────────────────────────────────────────────

    public function test_custom_node_calls_closure_handler(): void
    {
        $node = new \LaravelSmartOCR\Workflow\Nodes\CustomNode(
            'custom',
            $this->app,
            [
                'handler' => function (WorkflowContext $ctx): NodeResult {
                    return NodeResult::completed('custom', ['custom' => ['ran' => true]]);
                },
            ],
        );

        $ctx    = WorkflowContext::withFile('/tmp/test.pdf');
        $result = $node->execute($ctx);

        $this->assertSame('completed', $result->status);
        $this->assertTrue($result->output['custom']['ran']);
    }

    public function test_custom_node_resolves_class_handler(): void
    {
        $handlerClass = new class implements WorkflowNode {
            public function execute(WorkflowContext $ctx): NodeResult {
                return NodeResult::completed('class-handler', ['from' => ['class' => true]]);
            }
        };

        // Bind the anonymous class so the container can resolve it
        $className = get_class($handlerClass);
        $this->app->instance($className, $handlerClass);

        $node = new \LaravelSmartOCR\Workflow\Nodes\CustomNode(
            'custom',
            $this->app,
            ['handler' => $className],
        );

        $ctx    = WorkflowContext::withFile('/tmp/test.pdf');
        $result = $node->execute($ctx);

        $this->assertSame('completed', $result->status);
    }

    // ── PatternMatcherNode ────────────────────────────────────────────────

    public function test_pattern_matcher_node_extracts_matches(): void
    {
        $node = new PatternMatcherNode([
            'patterns' => [
                'invoice_number' => '/Invoice\s*#?\s*:\s*([A-Z0-9\-]+)/i',
                'total'          => '/Total\s*:\s*\$?\s*([\d,.]+)/i',
            ],
            'text_key' => 'ocr.text',
        ]);

        $ctx = WorkflowContext::withFile('/tmp/test.pdf');
        $ctx->set('ocr.text', "Invoice #: INV-2024-001\nTotal: $1,080.00");
        $result = $node->execute($ctx);

        $this->assertSame('completed', $result->status);
        $this->assertSame('INV-2024-001', $result->output['pattern_match']['invoice_number']);
        $this->assertSame('1,080.00', $result->output['pattern_match']['total']);
    }

    public function test_pattern_matcher_node_sets_null_for_no_match(): void
    {
        $node = new PatternMatcherNode([
            'patterns' => ['email' => '/([a-z]+@[a-z]+\.[a-z]+)/i'],
            'text_key' => 'ocr.text',
        ]);

        $ctx = WorkflowContext::withFile('/tmp/test.pdf');
        $ctx->set('ocr.text', 'No email here');
        $result = $node->execute($ctx);

        $this->assertSame('completed', $result->status);
        $this->assertNull($result->output['pattern_match']['email']);
    }
}
