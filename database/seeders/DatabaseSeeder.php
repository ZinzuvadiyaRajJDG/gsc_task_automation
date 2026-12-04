<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/** Safe for production: idempotent, creates no users and no passwords. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([InitialClientSeeder::class, AutomationDefaultsSeeder::class]);
    }
}
