<?php declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trained_agents', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('slug', 100)->unique();
            $table->string('document_type', 50)->index();
            $table->unsignedInteger('version')->default(1);
            $table->string('status', 20)->default('draft')->index(); // draft|active|archived
            $table->text('instructions')->nullable();
            $table->json('field_definitions')->nullable();     // [{name, type, aliases, description, required}]
            $table->json('validation_config')->nullable();     // {rules: {field: "required|numeric"}}
            $table->json('classification_config')->nullable(); // {extra_keywords: [...]}
            $table->json('training_config')->nullable();       // {pattern_threshold, min_confidence}
            $table->timestamp('trained_at')->nullable();
            $table->unsignedInteger('example_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trained_agents');
    }
};
