<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/** Secure administrator setup: interactive, password never passed on the command line or stored in code. */
class CreateAdmin extends Command
{
    protected $signature = 'app:create-admin {--name= : Full name} {--email= : Login email} {--force : Allow creating another administrator}';

    protected $description = 'Create an administrator account (password is entered interactively)';

    public function handle(): int
    {
        if (User::where('role', User::ROLE_ADMIN)->exists() && ! $this->option('force')) {
            $this->error('An administrator already exists. Use --force to add another, or manage users in the app.');

            return self::FAILURE;
        }

        $name = $this->option('name') ?: text('Full name', required: true);
        $email = strtolower($this->option('email') ?: text('Email address', required: true));
        $pwd = password('Password (min 12 characters, mixed case, with a number)', required: true);
        $confirm = password('Confirm password', required: true);

        $v = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $pwd, 'password_confirmation' => $confirm],
            ['name' => 'required|max:120', 'email' => 'required|email|unique:users,email', 'password' => ['required', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()]],
        );
        if ($v->fails()) {
            foreach ($v->errors()->all() as $e) {
                $this->error($e);
            }

            return self::FAILURE;
        }

        User::create(['name' => $name, 'email' => $email, 'password' => $pwd, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->info("Administrator {$email} created.");

        return self::SUCCESS;
    }
}
