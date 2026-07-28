<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Services\InstrumentQuotePoll;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Slice 01, step 4 — poll per-expiry futures quotes into `instrument_quotes`.
 *
 * Collects open interest, depth and the circuit band. OI is the reason this stream exists: it is
 * absent from the candle API, non-backfillable intraday, and today exists for no futures contract
 * except the front month of a captured option chain.
 *
 *   php artisan futures:poll-quotes --dry
 *   php artisan futures:poll-quotes
 */
class PollFuturesQuotesCommand extends Command
{
    protected $signature = 'futures:poll-quotes
        {--dry : Fetch and report, but write nothing}
        {--as-of= : Stamp this cycle instant (UTC) instead of now}';

    protected $description = 'Poll per-expiry futures quotes (OI, depth, circuit) into instrument_quotes (policy-driven).';

    public function handle(InstrumentQuotePoll $poll): int
    {
        $asOf = $this->option('as-of')
            ? CarbonImmutable::parse((string) $this->option('as-of'), 'UTC')
            : CarbonImmutable::now('UTC');

        $dry = (bool) $this->option('dry');
        $result = $poll->poll($asOf, $dry);

        $this->info(sprintf(
            'futures:poll-quotes — %d instruments, %d quotes%s, %d observations, %d skipped, %d failed.',
            $result['instruments'], $result['quotes'], $dry ? ' (dry run, nothing written)' : '',
            $result['observations'], $result['skipped'], $result['failed']
        ));

        // Non-zero only when nothing could be collected at all, so a scheduler alert means "the
        // pipeline is down" rather than "one illiquid contract had no quote".
        return $result['instruments'] > 0 || $result['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
