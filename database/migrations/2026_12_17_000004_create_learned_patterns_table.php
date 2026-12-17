<?php declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learned_patterns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trained_agent_id')->constrained('trained_agents')->cascadeOnDelete();
            $table->unsignedInteger('agent_version')->default(1);
            $table->string('field_name', 100)->index();
            $table->string('pattern_type', 30)->default('prefix'); // prefix|keyword_set|regex
            $table->text('pattern');               // the actual regex string
            $table->json('trigger_terms')->nullable();
            $table->unsignedInteger('priority')->default(0);
            $table->float('precision_score')->default(0.0);
            $table->float('recall_score')->default(0.0);
            $table->unsignedInteger('sample_count')->default(0);
            $table->unsignedInteger('hit_count')->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->index(['trained_agent_id', 'field_name', 'is_active']);
            $table->index(['trained_agent_id', 'agent_version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learned_patterns');
    }
};
