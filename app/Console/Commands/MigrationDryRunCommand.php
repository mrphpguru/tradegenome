<?php

namespace App\Console\Commands;

use App\Domain\Migration\DTOs\LegacyMigrationPlan;
use App\Domain\Migration\Services\MigrationPlanCalculator;
use App\Domain\Trades\Models\Trade;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Phase 5 step 5a dry-run CLI: previews what the migration would do
 * WITHOUT writing anything.
 *
 *   php artisan migration:dry-run                # every user with legacy trades
 *   php artisan migration:dry-run --user=N       # one user
 *
 * Exit code:
 *   0 — no anomalies detected, migration is safe to attempt
 *   1 — anomalies present; migration must NOT proceed until resolved
 *       (strict halting per docs/LEGACY_CUTOVER.md §12 decision 6)
 */
class MigrationDryRunCommand extends Command
{
    protected $signature = 'migration:dry-run
        {--user= : User ID to dry-run (omit to dry-run every user with legacy trades)}';

    protected $description = 'Preview the legacy → execution migration for one or all users. NO WRITES.';

    public function handle(MigrationPlanCalculator $calculator): int
    {
        $users = $this->resolveUsers();
        if ($users === null) {
            return self::FAILURE;
        }

        if ($users->isEmpty()) {
            $this->info('No users with legacy trades. Nothing to dry-run.');
            return self::SUCCESS;
        }

        $totalAnomalies = 0;

        foreach ($users as $user) {
            $plan = $calculator->planFor($user);
            $this->renderUserPlan($plan);
            $totalAnomalies += $plan->anomalyCount();
        }

        $this->newLine();
        if ($totalAnomalies > 0) {
            $this->error("Dry-run found {$totalAnomalies} anomalies across the selected users.");
            $this->error('Migration must NOT proceed until every anomaly is resolved (decision of record §12-6 in docs/LEGACY_CUTOVER.md).');
            return self::FAILURE;
        }

        $this->info('Dry-run clean. Migration is safe to attempt for the selected users.');
        return self::SUCCESS;
    }

    /**
     * @return \Illuminate\Support\Collection<int, User>|null  null on failure
     */
    private function resolveUsers(): ?\Illuminate\Support\Collection
    {
        $userOption = $this->option('user');

        if ($userOption !== null) {
            $user = User::query()->find((int) $userOption);
            if ($user === null) {
                $this->error("User {$userOption} not found.");
                return null;
            }
            return collect([$user]);
        }

        $userIds = Trade::query()
            ->select('user_id')
            ->distinct()
            ->pluck('user_id');

        return User::query()->whereIn('id', $userIds)->orderBy('id')->get();
    }

    private function renderUserPlan(LegacyMigrationPlan $plan): void
    {
        $this->newLine();
        $this->info("User #{$plan->user->id} ({$plan->user->email})");
        $this->line("  legacy trades: {$plan->tradeCount()}");
        $this->line("  anomalies:     {$plan->anomalyCount()}");

        if ($plan->tradeCount() === 0) {
            return;
        }

        $rows = array_map(function ($diff) {
            $t = $diff->legacy;
            return [
                $t->id,
                $t->symbol,
                $t->side?->value ?? '—',
                $t->quantity ?? '—',
                $t->entry_price ?? '—',
                $t->exit_price ?? '—',
                $t->pnl ?? '—',
                $t->status?->value ?? '—',
                $diff->inferredDirection?->value ?? '—',
                $diff->hasAnomalies() ? 'YES' : 'no',
            ];
        }, $plan->diffs);

        $this->table(
            ['Legacy ID', 'Symbol', 'Side', 'Qty', 'Entry', 'Exit', 'PnL', 'Status', '→ Direction', 'Anomaly?'],
            $rows,
        );

        if (! $plan->hasAnomalies()) {
            return;
        }

        $this->line('  Anomaly breakdown:');
        foreach ($plan->anomalyBreakdown() as $kind => $count) {
            $this->line("    {$kind}: {$count}");
        }

        $this->line('  Details:');
        foreach ($plan->diffs as $diff) {
            foreach ($diff->anomalies as $anomaly) {
                $this->warn("    [{$anomaly->kind->value}] {$anomaly->detail}");
            }
        }
    }
}
