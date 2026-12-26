<?php

namespace Database\Seeders;

use App\Models\User;
use Dotenv\Dotenv;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Creates (or updates) the admin panel login from ADMIN_EMAIL / ADMIN_PASSWORD
 * (and optionally ADMIN_USERNAME, to sign in with instead of the email) in .env:
 *   php artisan db:seed --class=AdminUserSeeder
 */
class AdminUserSeeder extends Seeder
{
    private const MIN_PASSWORD_LENGTH = 12;

    public function run(): void
    {
        // Read .env directly: once settings are cached (php artisan optimize,
        // done by deploy.sh), env() returns nothing outside the config files.
        $file = is_file(app()->environmentFilePath())
            ? Dotenv::parse((string) file_get_contents(app()->environmentFilePath()))
            : [];

        $email = env('ADMIN_EMAIL') ?: ($file['ADMIN_EMAIL'] ?? null);
        $password = env('ADMIN_PASSWORD') ?: ($file['ADMIN_PASSWORD'] ?? null);
        $username = env('ADMIN_USERNAME') ?: ($file['ADMIN_USERNAME'] ?? null);

        if (! $email || ! $password) {
            throw new RuntimeException('Set ADMIN_EMAIL and ADMIN_PASSWORD in .env first.');
        }

        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new RuntimeException('ADMIN_PASSWORD is too weak: use at least '.self::MIN_PASSWORD_LENGTH.' characters.');
        }

        $byEmail = User::where('email', $email)->first();
        $byUsername = $username ? User::where('username', $username)->first() : null;

        if ($byEmail && $byUsername && ! $byEmail->is($byUsername)) {
            throw new RuntimeException("The username \"{$username}\" belongs to another user. Choose a different ADMIN_USERNAME.");
        }

        // A known username with a new email: the same admin, whose email changed.
        ($byEmail ?? $byUsername ?? new User)
            ->fill(array_filter(['name' => 'Admin', 'email' => $email, 'username' => $username, 'password' => $password]))
            ->save();

        $this->command?->info('Admin login ready: '.($username ?: $email));
    }
}
