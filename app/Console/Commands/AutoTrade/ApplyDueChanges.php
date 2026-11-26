<?php

namespace App\Console\Commands\AutoTrade;

use App\Domain\AutoTrade\Services\AutoTradeChangeService;
use Illuminate\Console\Command;

/** Puts into force every riskier auto trade change whose wait is over (doc 98 §6.2). Runs every minute. */
class ApplyDueChanges extends Command
{
    protected $signature = 'auto-trade:apply-due';

    protected $description = 'Apply auto trade setting changes whose wait is over';

    public function handle(AutoTradeChangeService $changes): int
    {
        $n = $changes->applyDue();
        if ($n > 0) {
            $this->info("Applied {$n} change(s).");
        }

        return self::SUCCESS;
    }
}
