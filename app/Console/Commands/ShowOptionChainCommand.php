<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Services\OptionChainAnalytics;
use Illuminate\Console\Command;

/**
 * MD-2 ② — print the derived view (PCR / max-pain / expected range / buildup +
 * top OI additions) from the latest stored capture for an underlying.
 */
class ShowOptionChainCommand extends Command
{
    protected $signature = 'market:chain-view {underlying} {--span=5}';

    protected $description = 'Show derived option-chain analytics from the latest stored capture (MD-2).';

    public function handle(OptionChainAnalytics $analytics): int
    {
        $v = $analytics->latestView(strtoupper($this->argument('underlying')), (int) $this->option('span'));

        if ($v === null) {
            $this->error('No captures stored for that underlying.');

            return self::FAILURE;
        }

        $this->info("{$v->underlying} · exp {$v->expiry} · captured {$v->capturedAt->format('d M H:i')}");
        $this->line('  Future ref : '.($v->futureRef ?? '—').'   ATM '.($v->atmStrike ?? '—'));
        $this->line("  PCR full   : ".($v->pcrFull ?? '—')."   ATM ".($v->pcrAtm ?? '—')."   ±{$v->bandSpan} ".($v->pcrBand ?? '—'));
        $this->line('  Max pain   : '.($v->maxPain ?? '—'));
        $this->line('  Exp. range : '.($v->expectedLow ?? '—').' — '.($v->expectedHigh ?? '—'));
        $this->line('  Buildup    : '.($v->buildup?->label ?? '— (need an earlier capture today)'));

        if ($v->referenceAt !== null) {
            $this->newLine();
            $this->line('  Top CE OI added (resistance):');
            foreach ($v->topCeAdditions() as $s) {
                $this->line(sprintf('    %-10s +%s', number_format($s->strike, 0), number_format($s->ceOiChange)));
            }
            $this->line('  Top PE OI added (support):');
            foreach ($v->topPeAdditions() as $s) {
                $this->line(sprintf('    %-10s +%s', number_format($s->strike, 0), number_format($s->peOiChange)));
            }
        }

        return self::SUCCESS;
    }
}
