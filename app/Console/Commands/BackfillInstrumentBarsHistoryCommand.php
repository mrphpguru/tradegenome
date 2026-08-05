<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Services\InstrumentBarSync;
use Illuminate\Console\Command;

/**
 * Fills the PAST of `instrument_bars` for policies that asked for history, walking backwards
 * until each one's `history_depth_days` is satisfied.
 *
 * Bounded on purpose. Five years of one-minute bars is ~470k rows per instrument and the provider
 * caps both the range per request and the requests per minute, so this walks a few windows per run
 * and stops. Re-running resumes from the oldest bar already stored — which makes it safe to put on
 * a schedule and simply leave alone until it reports every series complete.
 */
final class BackfillInstrumentBarsHistoryCommand extends Command
{
    protected $signature = 'market:backfill-history
        {--chunks=4 : Windows of 30 days to walk per instrument this run}
        {--instrument= : Restrict to one instrument symbol}
        {--dry : Fetch and report without writing}';

    protected $description = 'Backfill historical bars into instrument_bars for policies with backfill enabled';

    public function handle(InstrumentBarSync $sync): int
    {
        $dry = (bool) $this->option('dry');

        $result = $sync->backfill(
            maxChunks: max(1, (int) $this->option('chunks')),
            dryRun: $dry,
            onlySymbol: $this->option('instrument') ? (string) $this->option('instrument') : null,
        );

        $this->info(sprintf(
            'market:backfill-history — %d instrument(s), %s bars%s, %d complete, %d failed.',
            $result['instruments'],
            number_format($result['bars']),
            $dry ? ' (dry run, nothing written)' : '',
            $result['complete'],
            $result['failed'],
        ));

        if ($result['instruments'] > 0 && $result['complete'] < $result['instruments']) {
            $this->line('  Not finished — run again to walk further back.');
        }

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
