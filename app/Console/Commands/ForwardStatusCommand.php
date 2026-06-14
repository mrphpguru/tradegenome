<?php

namespace App\Console\Commands;

use App\Domain\Validation\Models\ForwardTest;
use Illuminate\Console\Command;

/**
 * FT-1 — show forward tests: current performance and deviation from the in-sample baseline,
 * answering "the backtest looked good — what happened in the market afterwards?"
 */
class ForwardStatusCommand extends Command
{
    protected $signature = 'forward:status {id? : A specific forward test id}';

    protected $description = 'Show forward test status and backtest-vs-forward deviation (FT-1).';

    public function handle(): int
    {
        $tests = $this->argument('id')
            ? ForwardTest::query()->whereKey($this->argument('id'))->get()
            : ForwardTest::query()->latest('id')->get();

        if ($tests->isEmpty()) {
            $this->warn('No forward tests.');

            return self::SUCCESS;
        }

        foreach ($tests as $test) {
            $snap = $test->latestSnapshot();
            $this->newLine();
            $this->line("#{$test->id}  {$test->strategy?->name}  ({$test->instrument} {$test->granularity})  [{$test->status->label()}]");
            $this->line("Deployed: {$test->deployedAt()->toDateString()}  ·  last advanced: ".($test->last_evaluated_at?->toDateTimeString() ?? '—'));

            if ($snap === null) {
                $this->warn('  No snapshots yet — run forward:advance.');

                continue;
            }

            $this->line("  Signals {$snap->signals_to_date} · trades {$snap->trades_completed}".($snap->open_position ? ' · 1 open' : ''));
            $this->line("  Net ₹".number_format((float) $snap->net_capital, 2)." ({$snap->net_return_pct}%) · maxDD {$snap->net_max_drawdown_pct}%");

            if ($snap->deviation && ($snap->deviation['expected']['winRatePct'] ?? null) !== null) {
                $d = $snap->deviation;
                $this->line("  Backtest vs Forward (n={$d['n']}):");
                $this->line("    win rate   backtest {$d['expected']['winRatePct']}%  →  forward {$d['live']['winRatePct']}%");
                $this->line("    net return backtest {$d['expected']['netReturnPct']}%  →  forward {$d['live']['netReturnPct']}%");
            }
        }

        return self::SUCCESS;
    }
}
