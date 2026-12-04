<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Property-level totals and per-day rows. Original values exactly as returned by the API.
        Schema::create('gsc_property_data', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('gsc_fetch_run_id')->constrained('gsc_fetch_runs')->restrictOnDelete();
            $table->foreignId('analysis_run_id')->nullable()->constrained('analysis_runs')->nullOnDelete();
            $table->string('property_identifier');
            $table->string('search_type', 20);
            $table->string('period', 10); // current | previous
            $table->string('granularity', 10); // total | daily
            $table->string('row_key', 12); // 'total' or YYYY-MM-DD
            $table->date('data_date')->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedBigInteger('clicks');
            $table->unsignedBigInteger('impressions');
            $table->double('ctr');       // fraction (0-1) as returned by the API
            $table->double('position');  // average position as returned by the API
            $table->boolean('is_incomplete')->default(false);
            $table->timestamp('fetched_at');
            $table->timestamps();
            $table->unique(['gsc_fetch_run_id', 'period', 'granularity', 'row_key'], 'gsc_property_unique');
            $table->index(['client_id', 'start_date', 'end_date']);
        });

        Schema::create('gsc_page_data', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('gsc_fetch_run_id')->constrained('gsc_fetch_runs')->restrictOnDelete();
            $table->foreignId('analysis_run_id')->nullable()->constrained('analysis_runs')->nullOnDelete();
            $table->string('property_identifier');
            $table->string('search_type', 20);
            $table->string('period', 10);
            $table->date('start_date');
            $table->date('end_date');
            $table->text('page');
            $table->char('page_hash', 40);
            $table->unsignedBigInteger('clicks');
            $table->unsignedBigInteger('impressions');
            $table->double('ctr');
            $table->double('position');
            $table->timestamp('fetched_at');
            $table->timestamps();
            $table->unique(['gsc_fetch_run_id', 'period', 'page_hash'], 'gsc_page_unique');
            $table->index(['client_id', 'start_date', 'end_date']);
            $table->index(['gsc_fetch_run_id', 'page_hash']);
        });

        // Query rows. page_hash = '' for query-only rows; set when the row is a query x page association.
        Schema::create('gsc_query_data', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('gsc_fetch_run_id')->constrained('gsc_fetch_runs')->restrictOnDelete();
            $table->foreignId('analysis_run_id')->nullable()->constrained('analysis_runs')->nullOnDelete();
            $table->string('property_identifier');
            $table->string('search_type', 20);
            $table->string('period', 10);
            $table->date('start_date');
            $table->date('end_date');
            $table->text('query');
            $table->char('query_hash', 40);
            $table->text('page')->nullable();
            $table->char('page_hash', 40)->default('');
            $table->unsignedBigInteger('clicks');
            $table->unsignedBigInteger('impressions');
            $table->double('ctr');
            $table->double('position');
            $table->timestamp('fetched_at');
            $table->timestamps();
            $table->unique(['gsc_fetch_run_id', 'period', 'query_hash', 'page_hash'], 'gsc_query_unique');
            $table->index(['client_id', 'start_date', 'end_date']);
            $table->index(['gsc_fetch_run_id', 'query_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gsc_query_data');
        Schema::dropIfExists('gsc_page_data');
        Schema::dropIfExists('gsc_property_data');
    }
};
