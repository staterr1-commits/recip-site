<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Creates (or confirms) the site owner's administrator account for sign-in
 * with Google. The account gets a long random password that is never shown:
 * the owner signs in with the Google account of the same address.
 */
class AdminOwner extends Command
{
    protected $signature = 'admin:owner {email : The owner\'s Google (Gmail) address} {--name=Owner : Display name}';

    protected $description = 'Create or confirm the owner administrator who signs in with Google';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Not a valid email address.');

            return self::FAILURE;
        }

        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();
        if ($user === null) {
            $user = new User;
            $user->forceFill(['name' => (string) $this->option('name'), 'email' => $email, 'password' => Str::random(64), 'is_admin' => true])->save();
            $this->info("Owner account created (user #{$user->id}), with full administrator rights. Sign in with Google at /admin/login.");

            return self::SUCCESS;
        }

        if (! $user->is_admin) {
            $user->forceFill(['is_admin' => true])->save();
        }
        $this->info("Owner account confirmed (user #{$user->id}), with full administrator rights.");

        return self::SUCCESS;
    }
}
