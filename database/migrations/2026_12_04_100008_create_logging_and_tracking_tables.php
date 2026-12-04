<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event', 60)->index();
            $table->string('status', 15)->default('info')->index(); // success | failure | info
            $table->string('subject_type', 60)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->text('description')->nullable();
            $table->json('context')->nullable(); // sanitised - never secrets
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('time_tracking', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('analysis_run_id')->nullable()->constrained('analysis_runs')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('cycle_label', 60)->nullable();
            $table->decimal('manual_review_minutes', 8, 2)->nullable();
            $table->decimal('ai_assisted_review_minutes', 8, 2)->nullable();
            $table->unsignedInteger('server_execution_seconds')->nullable();
            $table->decimal('human_review_minutes', 8, 2)->nullable();
            $table->unsignedInteger('opportunities_detected')->default(0);
            $table->unsignedInteger('tasks_generated')->default(0);
            $table->unsignedInteger('tasks_accepted')->default(0);
            $table->unsignedInteger('tasks_edited')->default(0);
            $table->unsignedInteger('tasks_rejected')->default(0);
            $table->unsignedInteger('tasks_pending')->default(0);
            $table->unsignedInteger('duplicates_skipped')->default(0);
            $table->text('data_gaps')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_request_logs', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->default('gemini');
            $table->string('model', 80)->nullable();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('analysis_run_id')->nullable()->constrained('analysis_runs')->nullOnDelete();
            $table->foreignId('seo_opportunity_id')->nullable()->constrained('seo_opportunities')->nullOnDelete();
            $table->string('purpose', 30)->default('task_generation'); // task_generation | connection_test
            $table->string('request_hash', 64)->nullable()->index();   // safe reuse of valid responses
            $table->string('status', 20)->index(); // success | failed | blocked | invalid
            $table->string('generation_status', 30)->nullable();
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->text('error_message')->nullable(); // sanitised
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_request_logs');
        Schema::dropIfExists('time_tracking');
        Schema::dropIfExists('activity_logs');
    }
};
