<?php

namespace App\Console\Commands;

use App\Domain\WorkflowEvents\Repositories\WorkflowEventRepository;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Plain-text friction report. Per-user, no cross-user aggregation, no charts.
 *
 *   php artisan workflow:summary --user=1 --days=7
 *   php artisan workflow:summary --days=30        # iterates all users
 */
class WorkflowSummaryCommand extends Command
{
    protected $signature = 'workflow:summary {--user=* : One or more user IDs. Omit to summarise every user.} {--days=7 : Window in days.}';

    protected $description = 'Print a per-trader friction summary derived from workflow_events.';

    public function handle(WorkflowEventRepository $repo): int
    {
        $days  = max(1, (int) $this->option('days'));
        $since = CarbonImmutable::now()->subDays($days);

        $userIds = $this->option('user');
        $users = $userIds
            ? User::query()->whereIn('id', $userIds)->get()
            : User::query()->get();

        if ($users->isEmpty()) {
            $this->warn('No users found.');

            return self::SUCCESS;
        }

        $this->line(sprintf('Workflow summary — last %d days (since %s)', $days, $since->toDateString()));
        $this->newLine();

        foreach ($users as $user) {
            $this->reportUser($user, $since, $repo);
        }

        return self::SUCCESS;
    }

    private function reportUser(User $user, CarbonImmutable $since, WorkflowEventRepository $repo): void
    {
        $counts        = $repo->countByTypeForUser($user->id, $since);
        $secondsToLeg  = $repo->secondsToFirstLegForUser($user->id, $since);
        $failuresByVerb = $repo->actionFailuresByVerbForUser($user->id, $since);
        $journalLag    = $repo->journalLagSecondsForUser($user->id, $since);
        $missingJrnl   = $repo->closesWithoutJournalForUser($user->id, $since);
        $revisits      = $repo->workspaceRevisitsForUser($user->id, $since);

        $this->line(str_repeat('─', 60));
        $this->line(sprintf('User #%d  %s', $user->id, $user->email));
        $this->line(str_repeat('─', 60));

        if ($counts->isEmpty()) {
            $this->line('  (no events recorded)');
            $this->newLine();

            return;
        }

        $this->line('Event counts:');
        foreach ($counts as $type => $total) {
            $this->line(sprintf('  %-30s %d', $type, $total));
        }
        $this->newLine();

        $this->line('Time from open → first leg (seconds):');
        if ($secondsToLeg === []) {
            $this->line('  (no completed open → leg pairs)');
        } else {
            $this->line(sprintf(
                '  n=%d  min=%d  median=%d  p90=%d  max=%d',
                count($secondsToLeg),
                min($secondsToLeg),
                $this->percentile($secondsToLeg, 50),
                $this->percentile($secondsToLeg, 90),
                max($secondsToLeg),
            ));
        }
        $this->newLine();

        $this->line('Action failures (the primary friction signal):');
        if ($failuresByVerb->isEmpty()) {
            $this->line('  (none)');
        } else {
            foreach ($failuresByVerb as $verb => $count) {
                $this->line(sprintf('  %-20s %d', $verb, $count));
            }
        }
        $this->newLine();

        $this->line('Journal lag after close (seconds):');
        if ($journalLag === []) {
            $this->line('  (no journals saved in window)');
        } else {
            $this->line(sprintf(
                '  n=%d  median=%d  p90=%d',
                count($journalLag),
                $this->percentile($journalLag, 50),
                $this->percentile($journalLag, 90),
            ));
        }
        $this->line(sprintf('  closed-with-no-journal: %d', $missingJrnl));
        $this->newLine();

        if ($revisits->isNotEmpty()) {
            $this->line(sprintf('Executions re-visited across ≥3 sessions: %d', $revisits->count()));
            $this->newLine();
        }
    }

    /**
     * @param list<int> $values
     */
    private function percentile(array $values, int $pct): int
    {
        sort($values);
        $n = count($values);
        $idx = (int) floor(($pct / 100) * ($n - 1));

        return $values[max(0, min($n - 1, $idx))] ?? 0;
    }
}
