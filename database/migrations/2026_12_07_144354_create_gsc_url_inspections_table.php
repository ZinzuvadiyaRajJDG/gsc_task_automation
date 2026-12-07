<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Latest Google URL Inspection result per client page. This is Google's last known state of the page
     * (index status and structured-data results), not a live crawl by this application.
     */
    public function up(): void
    {
        Schema::create('gsc_url_inspections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('property_identifier');
            $table->text('url');
            $table->char('url_hash', 40);
            $table->string('verdict', 30)->nullable();
            $table->string('coverage_state')->nullable();
            $table->string('indexing_state', 60)->nullable();
            $table->string('robots_txt_state', 60)->nullable();
            $table->string('page_fetch_state', 60)->nullable();
            $table->timestamp('last_crawl_at')->nullable();
            $table->text('google_canonical')->nullable();
            $table->text('user_canonical')->nullable();
            $table->string('rich_verdict', 30)->nullable();
            $table->json('rich_items')->nullable();
            $table->dateTime('inspected_at');
            $table->timestamps();

            $table->unique(['client_id', 'url_hash']);
            $table->index(['client_id', 'inspected_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gsc_url_inspections');
    }
};
