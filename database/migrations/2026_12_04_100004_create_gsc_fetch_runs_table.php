<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per collection run = one immutable evidence snapshot.
        Schema::create('gsc_fetch_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('gsc_connection_id')->nullable()->constrained('gsc_connections')->nullOnDelete();
            $table->foreignId('analysis_run_id')->nullable()->constrained('analysis_runs')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('trigger', 20)->default('manual'); // manual | scheduled | cli
            $table->string('property_identifier');
            $table->string('search_type', 20)->default('web');
            $table->date('current_start');
            $table->date('current_end');
            $table->date('previous_start');
            $table->date('previous_end');
            $table->string('status', 20)->default('running')->index(); // running|completed|partial|failed
            // Unique while running (execution lock persisted in DB); NULL afterwards.
            $table->string('active_key', 64)->nullable()->unique();
            $table->string('data_state', 10)->default('all'); // GSC dataState used for the requests
            $table->json('request_config')->nullable();
            $table->json('completeness')->nullable();   // first_incomplete_date, period completeness verdicts
            $table->json('data_gaps')->nullable();      // truncation, anonymised-query coverage, missing datasets
            $table->json('stats')->nullable();          // row counts per dataset
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['client_id', 'search_type', 'current_start', 'current_end', 'previous_start', 'previous_end'], 'gsc_fetch_runs_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gsc_fetch_runs');
    }
};
