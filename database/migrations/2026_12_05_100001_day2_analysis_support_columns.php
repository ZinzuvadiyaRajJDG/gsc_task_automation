<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('analysis_runs', function (Blueprint $table) {
            $table->foreignId('gsc_fetch_run_id')->nullable()->after('user_id')->constrained('gsc_fetch_runs')->nullOnDelete();
            // Non-null while the run is active: unique => at most one active analysis per client (DB-persisted lock).
            $table->string('active_key', 64)->nullable()->unique()->after('idempotency_key');
            $table->json('summary')->nullable();          // property-level comparison, stage results
            $table->json('options')->nullable();          // use_stored, etc.
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->timestamp('heartbeat_at')->nullable();
        });

        Schema::table('seo_opportunities', function (Blueprint $table) {
            $table->unsignedSmallInteger('rank')->nullable();                     // position in the run's priority ordering
            $table->string('generation_status', 20)->nullable()->index();          // pending|generated|failed|skipped|covered
            $table->unsignedTinyInteger('generation_attempts')->default(0);
            $table->text('generation_error')->nullable();                          // sanitised
            $table->text('skip_reason')->nullable();
            $table->foreignId('covered_by_task_id')->nullable()->constrained('seo_tasks')->nullOnDelete();
        });

        Schema::table('ai_request_logs', function (Blueprint $table) {
            $table->json('response_payload')->nullable(); // validated structured output only (never credentials), enables safe reuse
        });

        Schema::table('seo_tasks', function (Blueprint $table) {
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->text('edit_request')->nullable(); // latest "request edits" comment
        });

        Schema::table('time_tracking', function (Blueprint $table) {
            $table->unique('analysis_run_id');
        });
    }

    public function down(): void
    {
        Schema::table('time_tracking', fn (Blueprint $t) => $t->dropUnique(['analysis_run_id']));
        Schema::table('seo_tasks', function (Blueprint $t) {
            $t->dropConstrainedForeignId('approved_by');
            $t->dropColumn(['approved_at', 'started_at', 'edit_request']);
        });
        Schema::table('ai_request_logs', fn (Blueprint $t) => $t->dropColumn('response_payload'));
        Schema::table('seo_opportunities', function (Blueprint $t) {
            $t->dropConstrainedForeignId('covered_by_task_id');
            $t->dropColumn(['rank', 'generation_status', 'generation_attempts', 'generation_error', 'skip_reason']);
        });
        Schema::table('analysis_runs', function (Blueprint $t) {
            $t->dropConstrainedForeignId('gsc_fetch_run_id');
            $t->dropColumn(['active_key', 'summary', 'options', 'retry_count', 'heartbeat_at']);
        });
    }
};
