<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // GeminiService::usedToday() filters by purpose and requested_at on every generation attempt.
        Schema::table('ai_request_logs', fn (Blueprint $t) => $t->index(['purpose', 'requested_at'], 'ai_logs_purpose_requested_idx'));
        // Activity-log viewer and pruning: heartbeat rows are selected by event + age.
        Schema::table('activity_logs', fn (Blueprint $t) => $t->index(['event', 'created_at'], 'activity_event_created_idx'));
        Schema::table('activity_logs', fn (Blueprint $t) => $t->index(['client_id', 'created_at'], 'activity_client_created_idx'));
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $t) {
            $t->dropIndex('activity_client_created_idx');
            $t->dropIndex('activity_event_created_idx');
        });
        Schema::table('ai_request_logs', fn (Blueprint $t) => $t->dropIndex('ai_logs_purpose_requested_idx'));
    }
};
