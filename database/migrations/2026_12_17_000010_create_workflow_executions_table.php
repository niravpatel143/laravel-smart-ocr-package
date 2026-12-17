<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_executions', function (Blueprint $table): void {
            $table->id();
            $table->string('workflow_name');
            $table->enum('status', ['pending', 'running', 'paused', 'completed', 'failed'])->default('pending');
            $table->text('file_path')->nullable();
            $table->json('context')->nullable();
            $table->string('current_node')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_executions');
    }
};
