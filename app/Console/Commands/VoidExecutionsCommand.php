<?php

namespace App\Console\Commands;

use App\Domain\Execution\Exceptions\InvalidExecutionStateTransition;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Services\ExecutionService;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Void recorded trades that did not happen as recorded (36_COINDCX_ACCOUNT_SYNC.md P2: the ticket trades #70-73,
 * replaced by the CoinDCX fills). Scoped to one user; each trade is kept with the reason, analytics skip it.
 */
final class VoidExecutionsCommand extends Command
{
    protected $signature = 'executions:void {ids* : execution ids} {--user= : the owning user id (required)} {--reason= : why (required)}';

    protected $description = 'Void recorded trades of one user (kept with the reason; excluded from analytics)';

    public function handle(ExecutionService $executions): int
    {
        $user = (int) $this->option('user');
        $reason = trim((string) $this->option('reason'));
        if ($user <= 0 || $reason === '') {
            $this->error('--user and --reason are required.');

            return self::FAILURE;
        }
        $failed = 0;
        foreach ($this->argument('ids') as $id) {
            $e = StrategyExecution::query()->whereKey((int) $id)->where('user_id', $user)->first();
            if ($e === null) {
                $this->error("#{$id}: not a trade of user {$user}");
                $failed++;
                continue;
            }
            try {
                $e = $executions->void($e, $reason);
                $this->line("#{$e->id} {$e->symbol} voided (was realized {$e->realized_pnl})");
            } catch (InvalidExecutionStateTransition|InvalidArgumentException $ex) {
                $this->error("#{$id}: {$ex->getMessage()}");
                $failed++;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
