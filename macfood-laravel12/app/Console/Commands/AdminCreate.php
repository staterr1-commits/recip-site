<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/** Creates (or promotes) an administrator. The password is asked, never passed on the command line. */
class AdminCreate extends Command
{
    protected $signature = 'macfood:admin-create {email} {--name=Administrator}';

    protected $description = 'Create an administrator account for the internal admin area';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $password = (string) $this->secret('Password (min 12 characters)');
        $confirm = (string) $this->secret('Repeat password');

        $v = Validator::make(['email' => $email, 'password' => $password], [
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'max:255'],
        ]);
        if ($v->fails() || $password !== $confirm) {
            $this->error($v->fails() ? implode(' ', $v->errors()->all()) : 'Passwords do not match.');

            return self::FAILURE;
        }

        $user = User::query()->firstOrNew(['email' => $email]);
        $user->name = $user->name ?: (string) $this->option('name');
        $user->password = $password;
        $user->is_admin = true;
        $user->save();

        $this->info("Administrator ready: {$email}");

        return self::SUCCESS;
    }
}
