<?php declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_reviews', function (Blueprint $table) {
            $table->id();

            // Document identity
            $table->string('document_path', 500)->nullable();
            $table->string('document_hash', 64)->nullable()->index();
            $table->string('document_type', 50)->index();

            // What the agent produced
            $table->string('agent_status', 30);              // needs_review | partially_completed | failed
            $table->json('extracted_data')->nullable();       // all extracted fields
            $table->json('issues')->nullable();               // serialised ValidationIssue[]
            $table->json('suggested_actions')->nullable();
            $table->json('execution_report')->nullable();

            // Why it was flagged
            $table->text('reason')->nullable();
            $table->string('flagged_by', 30)->default('agent'); // agent | developer | manual

            // Review outcome
            $table->string('status', 20)->default('pending')->index(); // pending | approved | rejected
            $table->unsignedBigInteger('reviewer_id')->nullable()->index();
            $table->text('reviewer_notes')->nullable();
            $table->timestamp('reviewed_at')->nullable();

            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['document_type', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_reviews');
    }
};
