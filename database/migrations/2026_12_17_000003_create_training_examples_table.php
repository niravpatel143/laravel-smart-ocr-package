<?php declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('training_examples', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trained_agent_id')->constrained('trained_agents')->cascadeOnDelete();
            $table->string('name', 100)->nullable();
            $table->string('document_path', 500)->nullable();
            $table->string('document_hash', 64)->nullable()->index();
            $table->longText('ocr_text');
            $table->json('ground_truth');              // {field: correct_value}
            $table->json('agent_output')->nullable();  // {field: extracted_value} from last run
            $table->json('field_scores')->nullable();  // {field: 0|1} accuracy per field
            $table->float('overall_score')->nullable();
            $table->string('source', 30)->default('manual'); // manual|approved_review|evaluation
            $table->unsignedBigInteger('review_id')->nullable()->index(); // FK to agent_reviews
            $table->timestamps();

            $table->index(['trained_agent_id', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('training_examples');
    }
};
