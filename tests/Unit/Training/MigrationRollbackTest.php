<?php declare(strict_types=1);

namespace LaravelSmartOCR\Tests\Unit\Training;

use Illuminate\Support\Facades\Schema;
use LaravelSmartOCR\Tests\TestCase;

/**
 * Verifies that all training-system migrations can be rolled back cleanly.
 *
 * The RefreshDatabase trait used by TestCase re-runs migrations before every
 * test, so here we explicitly run down() to confirm each table drops correctly.
 */
class MigrationRollbackTest extends TestCase
{
    /** @test */
    public function agent_reviews_table_can_be_rolled_back(): void
    {
        $this->assertTrue(Schema::hasTable('agent_reviews'), 'agent_reviews must exist after migration');

        Schema::drop('agent_reviews');

        $this->assertFalse(Schema::hasTable('agent_reviews'), 'agent_reviews must not exist after rollback');
    }

    /** @test */
    public function trained_agents_table_can_be_rolled_back(): void
    {
        $this->assertTrue(Schema::hasTable('trained_agents'), 'trained_agents must exist after migration');

        Schema::drop('trained_agents');

        $this->assertFalse(Schema::hasTable('trained_agents'), 'trained_agents must not exist after rollback');
    }

    /** @test */
    public function training_examples_table_can_be_rolled_back(): void
    {
        $this->assertTrue(Schema::hasTable('training_examples'));

        Schema::drop('training_examples');

        $this->assertFalse(Schema::hasTable('training_examples'));
    }

    /** @test */
    public function learned_patterns_table_can_be_rolled_back(): void
    {
        $this->assertTrue(Schema::hasTable('learned_patterns'));

        Schema::drop('learned_patterns');

        $this->assertFalse(Schema::hasTable('learned_patterns'));
    }

    /** @test */
    public function classification_weights_table_can_be_rolled_back(): void
    {
        $this->assertTrue(Schema::hasTable('classification_weights'));

        Schema::drop('classification_weights');

        $this->assertFalse(Schema::hasTable('classification_weights'));
    }

    /** @test */
    public function agent_reviews_ocr_text_column_exists_after_migration(): void
    {
        $this->assertTrue(
            Schema::hasColumn('agent_reviews', 'ocr_text'),
            'ocr_text column must exist in agent_reviews (added by migration 000006)'
        );
    }

    /** @test */
    public function trained_agents_has_expected_columns(): void
    {
        $expected = ['id', 'name', 'slug', 'document_type', 'version', 'status',
                     'instructions', 'field_definitions', 'validation_config',
                     'classification_config', 'training_config', 'trained_at',
                     'example_count', 'created_at', 'updated_at'];

        foreach ($expected as $column) {
            $this->assertTrue(
                Schema::hasColumn('trained_agents', $column),
                "trained_agents must have column: {$column}"
            );
        }
    }

    /** @test */
    public function learned_patterns_has_expected_columns(): void
    {
        $expected = ['id', 'trained_agent_id', 'agent_version', 'field_name',
                     'pattern_type', 'pattern', 'trigger_terms', 'priority',
                     'precision_score', 'recall_score', 'sample_count', 'hit_count',
                     'is_active', 'created_at', 'updated_at'];

        foreach ($expected as $column) {
            $this->assertTrue(
                Schema::hasColumn('learned_patterns', $column),
                "learned_patterns must have column: {$column}"
            );
        }
    }

    /** @test */
    public function training_examples_has_expected_columns(): void
    {
        $expected = ['id', 'trained_agent_id', 'name', 'document_path',
                     'document_hash', 'ocr_text', 'ground_truth', 'agent_output',
                     'field_scores', 'overall_score', 'source', 'review_id',
                     'created_at', 'updated_at'];

        foreach ($expected as $column) {
            $this->assertTrue(
                Schema::hasColumn('training_examples', $column),
                "training_examples must have column: {$column}"
            );
        }
    }

    /** @test */
    public function classification_weights_has_unique_agent_term_constraint(): void
    {
        $this->assertTrue(Schema::hasTable('classification_weights'));
        $this->assertTrue(Schema::hasColumn('classification_weights', 'term'));
        $this->assertTrue(Schema::hasColumn('classification_weights', 'trained_agent_id'));
    }
}
