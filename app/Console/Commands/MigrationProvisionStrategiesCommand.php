<?php

namespace App\Console\Commands;

use App\Domain\Migration\Services\LegacyStrategyProvisioner;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Phase 5 step 5a setup CLI: ensures every user with ≥1 legacy trade
 * has a "Legacy Trades" strategy with version 1 active.
 *
 *   php artisan migration:provision-strategies              # all users
 *   php artisan migration:provision-strategies --user=N     # one user
 *
 * Idempotent — safe to re-run any time.
 */
class MigrationProvisionStrategiesCommand extends Command
{
    protected $signature = 'migration:provision-strategies
        {--user= : User ID to provision (omit to provision every user with legacy trades)}';

    protected $description = 'Ensure every user with legacy trades has a "Legacy Trades" strategy ready to receive migrated executions.';

    public function handle(LegacyStrategyProvisioner $provisioner): int
    {
        $userOption = $this->option('user');

        if ($userOption !== null) {
            $user = User::query()->find((int) $userOption);
            if ($user === null) {
                $this->error("User {$userOption} not found.");
                return self::FAILURE;
            }
            $results = collect([$provisioner->provisionFor($user)]);
        } else {
            $results = $provisioner->provisionAll();
        }

        if ($results->isEmpty()) {
            $this->info('No users with legacy trades found — nothing to provision.');
            return self::SUCCESS;
        }

        $rows = $results->map(fn (array $r) => [
            $r['user']->id,
            $r['user']->email,
            $r['action'],
            $r['strategy_id'] !== null ? (string) $r['strategy_id'] : '—',
        ])->all();

        $this->table(['User ID', 'Email', 'Action', 'Strategy ID'], $rows);

        $created = $results->where('action', 'created')->count();
        $existing = $results->where('action', 'already_exists')->count();
        $skipped = $results->where('action', 'no_legacy_trades')->count();

        $this->info(
            "Done. Created: {$created}. Already provisioned: {$existing}. Skipped (no legacy trades): {$skipped}."
        );

        return self::SUCCESS;
    }
}
