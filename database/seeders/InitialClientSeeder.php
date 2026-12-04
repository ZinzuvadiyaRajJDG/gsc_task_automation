<?php

namespace Database\Seeders;

use App\Models\Client;
use Illuminate\Database\Seeder;

class InitialClientSeeder extends Seeder
{
    public function run(): void
    {
        // The GSC property identifier is intentionally left empty: it must be selected from the
        // properties Google reports, never assumed from the website URL.
        Client::firstOrCreate(
            ['website_host' => Client::normalizeHost('https://dobetterinc.com/')],
            ['name' => 'Do Better Inc.', 'website_url' => 'https://dobetterinc.com/', 'status' => Client::STATUS_ACTIVE, 'automation_enabled' => false],
        );
    }
}
