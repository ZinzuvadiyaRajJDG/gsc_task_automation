<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * LOCAL DEVELOPMENT ONLY. Refuses to run anywhere except APP_ENV=local.
 * Credentials come from .env (LOCAL_ADMIN_EMAIL / LOCAL_ADMIN_PASSWORD) - nothing is hard-coded.
 */
class LocalDevSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            $this->command?->error('LocalDevSeeder only runs when APP_ENV=local.');

            return;
        }

        $email = env('LOCAL_ADMIN_EMAIL', 'admin@seo-tool.test');
        $password = env('LOCAL_ADMIN_PASSWORD') ?: Str::password(16);

        User::updateOrCreate(['email' => $email], ['name' => 'Local Admin', 'password' => $password, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        User::updateOrCreate(['email' => 'member@seo-tool.test'], ['name' => 'Local Team Member', 'password' => $password, 'role' => User::ROLE_MEMBER, 'is_active' => true]);

        $this->call(DatabaseSeeder::class);
        $this->command?->info("Local users ready ({$email}, member@seo-tool.test). Password: see LOCAL_ADMIN_PASSWORD in .env");
    }
}
