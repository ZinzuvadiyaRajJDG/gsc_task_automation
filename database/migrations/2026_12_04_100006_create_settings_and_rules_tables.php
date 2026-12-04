<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->boolean('is_encrypted')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Global defaults (client_id NULL, scope_key 'global') and per-client overrides.
        Schema::create('seo_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('scope_key', 20)->default('global'); // 'global' or the client id
            $table->string('rule_key', 60);
            $table->json('value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['scope_key', 'rule_key']);
        });

        Schema::create('seo_rule_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seo_rule_id')->nullable()->constrained('seo_rules')->nullOnDelete();
            $table->string('scope_key', 20);
            $table->string('rule_key', 60);
            $table->json('old_value')->nullable();
            $table->json('new_value')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        // Single global row (client toggles live on clients.automation_enabled).
        Schema::create('automation_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->string('run_day', 10)->default('monday');
            $table->string('run_time', 5)->default('09:00');
            $table->string('timezone', 64)->default('Asia/Kolkata');
            $table->string('comparison_method', 40)->default('friday_thursday');
            $table->unsignedTinyInteger('task_cap')->default(3);
            $table->boolean('retry_enabled')->default(true);
            $table->unsignedTinyInteger('retry_attempts')->default(3);
            $table->unsignedSmallInteger('retry_interval_minutes')->default(60);
            $table->timestamp('last_scheduled_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_settings');
        Schema::dropIfExists('seo_rule_changes');
        Schema::dropIfExists('seo_rules');
        Schema::dropIfExists('application_settings');
    }
};
