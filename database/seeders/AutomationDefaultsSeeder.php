<?php

namespace Database\Seeders;

use App\Models\AutomationSetting;
use Illuminate\Database\Seeder;

class AutomationDefaultsSeeder extends Seeder
{
    public function run(): void
    {
        // Defaults per the project brief: Monday 09:00 Asia/Kolkata, max three tasks. Disabled until Day 3 wiring/approval.
        AutomationSetting::firstOrCreate([], ['enabled' => false]);
    }
}
