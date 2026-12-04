<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_settings', function (Blueprint $table) {
            $table->timestamp('last_slot_at')->nullable();            // the scheduled occurrence most recently dispatched
            $table->timestamp('last_cron_heartbeat_at')->nullable();  // only real scheduler ticks (source=cron) count as cron evidence
            $table->string('last_tick_source', 10)->nullable();       // cron | test | cli | web
            $table->timestamp('last_heartbeat_logged_at')->nullable();
        });

        // One row per (client, intended comparison periods): the idempotency anchor for scheduled analyses.
        Schema::create('automation_cycles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->date('current_start');
            $table->date('current_end');
            $table->date('previous_start');
            $table->date('previous_end');
            $table->string('method', 30);
            $table->timestamp('slot_at')->nullable();
            // pending | running | waiting_for_data | retry_wait | completed | partial | failed | skipped
            $table->string('status', 20)->default('pending')->index();
            $table->string('source', 10)->default('cron');
            $table->text('reason')->nullable();
            $table->string('failure_kind', 30)->nullable();
            $table->boolean('permanent')->default(false);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->foreignId('analysis_run_id')->nullable()->constrained('analysis_runs')->nullOnDelete();
            $table->timestamps();
            $table->unique(['client_id', 'current_start', 'current_end', 'previous_start', 'previous_end'], 'automation_cycle_unique');
        });

        Schema::table('seo_opportunities', function (Blueprint $table) {
            $table->string('generation_error_kind', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('seo_opportunities', fn (Blueprint $t) => $t->dropColumn('generation_error_kind'));
        Schema::dropIfExists('automation_cycles');
        Schema::table('automation_settings', fn (Blueprint $t) => $t->dropColumn(['last_slot_at', 'last_cron_heartbeat_at', 'last_tick_source', 'last_heartbeat_logged_at']));
    }
};
