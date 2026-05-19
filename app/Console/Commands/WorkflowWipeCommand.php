<?php

namespace App\Console\Commands;

use App\Domain\WorkflowEvents\Repositories\WorkflowEventRepository;
use Illuminate\Console\Command;

/**
 * Deletes a user's own workflow events. Honours the privacy stance documented
 * in docs/WORKFLOW_INSTRUMENTATION.md.
 *
 *   php artisan workflow:wipe --user=1
 */
class WorkflowWipeCommand extends Command
{
    protected $signature = 'workflow:wipe {--user= : The user ID whose events should be deleted.}';

    protected $description = 'Permanently delete a user\'s workflow events.';

    public function handle(WorkflowEventRepository $repo): int
    {
        $userId = (int) $this->option('user');

        if ($userId <= 0) {
            $this->error('Must specify --user=<id>');

            return self::FAILURE;
        }

        if (! $this->confirm("Delete all workflow events for user #{$userId}? This cannot be undone.", false)) {
            $this->line('Aborted.');

            return self::SUCCESS;
        }

        $deleted = $repo->wipeForUser($userId);
        $this->info("Deleted {$deleted} event(s) for user #{$userId}.");

        return self::SUCCESS;
    }
}
