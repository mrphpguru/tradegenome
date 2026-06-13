<?php

namespace App\Console\Commands;

use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Services\ContinuousFrontMonthBuilder;
use Illuminate\Console\Command;

/**
 * Dataset Explorer — Phase 5. Stitches the per-contract futures candles already in
 * market_candles into a continuous front-month series (real prices, rolls at each
 * front contract's data end). Read the result with DatasetQuery contractExpiry='front'.
 * Ingest the contracts first (dataset:ingest-candles --front-month over the months you need).
 */
class BuildContinuousCandlesCommand extends Command
{
    protected $signature = 'dataset:build-continuous
        {underlying : Underlying name (e.g. CRUDEOIL, NATURALGAS)}
        {--granularity=d1 : Dataset granularity (m1|m5|m15|h1|d1)}';

    protected $description = 'Build a continuous front-month candle series from stored per-contract candles (Dataset Explorer).';

    public function handle(ContinuousFrontMonthBuilder $builder): int
    {
        $granularity = Granularity::tryFrom((string) $this->option('granularity'));
        if ($granularity === null || ! in_array($granularity, [Granularity::M1, Granularity::M5, Granularity::M15, Granularity::H1, Granularity::D1], true)) {
            $this->error("Granularity [{$this->option('granularity')}] is not a candle interval (use m1|m5|m15|h1|d1).");

            return self::FAILURE;
        }

        $instrument = strtoupper($this->argument('underlying'));
        $written = $builder->build($instrument, $granularity, DataSource::SmartApiHistorical);

        if ($written === 0) {
            $this->warn("No per-contract candles stored for {$instrument} {$granularity->value} — ingest contracts first (dataset:ingest-candles --front-month).");

            return self::SUCCESS;
        }

        $this->info("Built {$written} continuous front-month bar(s) for {$instrument} {$granularity->value} — read with contractExpiry='front'.");

        return self::SUCCESS;
    }
}
