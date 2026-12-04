<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('website_url');
            // Normalised host (lower-case, no "www.") - guards against duplicate clients.
            $table->string('website_host')->unique();
            // Exact Search Console property identifier, e.g. "sc-domain:example.com" or "https://example.com/".
            // Never assumed to equal the website URL; set only when a property is selected.
            $table->string('gsc_property')->nullable();
            $table->string('status', 20)->default('active')->index();
            $table->boolean('automation_enabled')->default(false);
            $table->text('notes')->nullable();
            $table->timestamp('last_data_fetch_at')->nullable();
            $table->timestamp('last_analysis_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('client_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['client_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_user');
        Schema::dropIfExists('clients');
    }
};
