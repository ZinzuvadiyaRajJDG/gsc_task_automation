<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationSetting extends Model
{
    protected $table = 'automation_settings';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'retry_enabled' => 'boolean',
            'last_scheduled_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'last_slot_at' => 'datetime',
            'last_cron_heartbeat_at' => 'datetime',
            'last_heartbeat_logged_at' => 'datetime',
        ];
    }
}
