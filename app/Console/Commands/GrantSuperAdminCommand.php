<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Grant or revoke super-admin on a user account, by email. Super admins can reach
 * the admin-only system surfaces (instrument master, etc.).
 */
class GrantSuperAdminCommand extends Command
{
    protected $signature = 'user:super-admin {email : The user account email} {--revoke : Remove super-admin instead of granting}';

    protected $description = 'Grant (or --revoke) super-admin on a user account.';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if ($user === null) {
            $this->error("No user with email {$this->argument('email')}.");

            return self::FAILURE;
        }

        $user->is_super_admin = ! $this->option('revoke');
        $user->save();

        $this->info($user->is_super_admin
            ? "{$user->email} is now a super admin."
            : "{$user->email} is no longer a super admin.");

        return self::SUCCESS;
    }
}
