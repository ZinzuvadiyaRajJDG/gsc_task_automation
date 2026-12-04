<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analysis_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('trigger', 20)->default('manual'); // manual | scheduled
            $table->date('current_start');
            $table->date('current_end');
            $table->date('previous_start');
            $table->date('previous_end');
            $table->string('search_type', 20)->default('web');
            $table->string('status', 30)->default('queued')->index();
            $table->string('stage', 30)->nullable();
            $table->string('gsc_status', 30)->nullable();
            $table->string('ai_status', 30)->nullable();
            $table->unsignedInteger('opportunities_count')->default(0);
            $table->unsignedInteger('tasks_generated')->default(0);
            $table->unsignedInteger('duplicates_skipped')->default(0);
            $table->json('rules_snapshot')->nullable();
            $table->json('data_gaps')->nullable();
            $table->text('error_summary')->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['client_id', 'current_start', 'current_end']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analysis_runs');
    }
};
