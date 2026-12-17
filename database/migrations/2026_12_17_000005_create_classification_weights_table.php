<?php declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('classification_weights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trained_agent_id')->constrained('trained_agents')->cascadeOnDelete();
            $table->unsignedInteger('agent_version')->default(1);
            $table->string('term', 150);
            $table->float('weight')->default(1.0);
            $table->string('document_type', 50);
            $table->unsignedInteger('occurrence_count')->default(1);
            $table->timestamps();

            $table->unique(['trained_agent_id', 'term']);
            $table->index(['trained_agent_id', 'document_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('classification_weights');
    }
};
