<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_opportunities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('analysis_run_id')->constrained('analysis_runs')->restrictOnDelete();
            $table->string('type', 30)->index(); // click_decline | low_ctr | growing_impressions
            $table->string('entity_type', 10);   // page | query
            $table->text('entity');
            $table->char('entity_hash', 40);
            $table->text('related_page')->nullable(); // only with evidence of a query-to-page association
            $table->json('current_metrics')->nullable();
            $table->json('previous_metrics')->nullable();
            $table->json('changes')->nullable();
            $table->string('priority', 10)->nullable()->index(); // high | medium | low
            $table->decimal('priority_score', 8, 2)->nullable();
            $table->text('priority_reason')->nullable();
            $table->text('detection_reason')->nullable();
            $table->json('evidence')->nullable();
            $table->string('status', 30)->default('detected')->index();
            $table->string('dedupe_key', 64);
            $table->date('current_start');
            $table->date('current_end');
            $table->date('previous_start');
            $table->date('previous_end');
            $table->timestamps();
            $table->unique(['analysis_run_id', 'dedupe_key']);
        });

        Schema::create('seo_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('task_uid', 20)->unique(); // human-facing ID, e.g. TSK-000123
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('analysis_run_id')->nullable()->constrained('analysis_runs')->nullOnDelete();
            $table->foreignId('seo_opportunity_id')->nullable()->constrained('seo_opportunities')->nullOnDelete();
            $table->string('title');
            $table->string('type', 30);
            $table->string('priority', 10)->index();
            $table->text('url')->nullable();
            $table->text('query')->nullable();
            $table->date('current_start')->nullable();
            $table->date('current_end')->nullable();
            $table->date('previous_start')->nullable();
            $table->date('previous_end')->nullable();
            $table->json('metrics')->nullable();
            $table->text('finding')->nullable();
            $table->text('explanation')->nullable();
            $table->json('proposed_actions')->nullable();
            $table->text('verification_method')->nullable();
            $table->text('data_gaps')->nullable();
            $table->json('original_ai_content')->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('review_status', 20)->default('pending')->index();      // pending|accepted|edited|rejected
            $table->string('execution_status', 20)->default('not_started')->index(); // not_started|approved|in_progress|completed
            $table->string('canonical_key', 64)->index();
            // Unique while the task is open (not completed/rejected) => DB-level duplicate prevention.
            $table->string('open_key', 64)->nullable()->unique();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('task_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seo_task_id')->constrained('seo_tasks')->cascadeOnDelete();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision', 20); // accepted | edited | rejected | pending
            $table->text('comments')->nullable();
            $table->json('original_content')->nullable();
            $table->json('modified_content')->nullable();
            $table->timestamp('decided_at')->useCurrent();
            $table->timestamps();
        });

        Schema::create('task_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seo_task_id')->constrained('seo_tasks')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event', 40);
            $table->text('description')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_activity_logs');
        Schema::dropIfExists('task_reviews');
        Schema::dropIfExists('seo_tasks');
        Schema::dropIfExists('seo_opportunities');
    }
};
