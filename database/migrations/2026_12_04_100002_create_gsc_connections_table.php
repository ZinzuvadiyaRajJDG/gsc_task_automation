<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gsc_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('auth_type', 20); // service_account | oauth
            $table->string('status', 20)->default('not_connected')->index(); // not_connected|connected|error|revoked
            $table->string('property_identifier')->nullable();
            $table->string('permission_level', 40)->nullable(); // siteOwner, siteFullUser, siteRestrictedUser...
            $table->string('google_account_email')->nullable();
            $table->text('refresh_token')->nullable();   // encrypted via model cast
            $table->text('access_token')->nullable();    // encrypted via model cast
            $table->timestamp('access_token_expires_at')->nullable();
            $table->string('scopes')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->boolean('last_test_ok')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gsc_connections');
    }
};
