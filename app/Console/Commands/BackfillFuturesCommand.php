<?php

namespace App\Console\Commands;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Services\CandleIngestor;
use App\Domain\Dataset\Services\ContinuousFrontMonthBuilder;
use App\Domain\Dataset\Services\FuturesContractResolver;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Dataset Explorer — Phase 5. One-shot futures backfill: ingest every listed contract
 * for an underlying over the last N months (each fetch chunked under SmartAPI's per-
 * request cap), then build the continuous front-month series. Each contract contributes
 * its available history; the deepest reachable history is bounded by the oldest still-
 * listed contract (SmartAPI exposes candles via current tokens; expired ones drop off).
 */
class BackfillFuturesCommand extends Command
{
    protected $signature = 'dataset:backfill-futures
        {underlying : Underlying name (e.g. CRUDEOIL, NATURALGAS)}
        {--exchange=MCX : SmartAPI exchange segment}
        {--granularity=d1 : Dataset granularity (m1|m5|m15|h1|d1)}
        {--months=6 : How many months back to fetch}';

    protected $description = 'Backfill all listed futures contracts for an underlying, then build the continuous front-month series.';

    public function handle(FuturesContractResolver $resolver, CandleIngestor $ingestor, ContinuousFrontMonthBuilder $builder): int
    {
        $granularity = Granularity::tryFrom((string) $this->option('granularity'));
        if ($granularity === null || ! in_array($granularity, [Granularity::M1, Granularity::M5, Granularity::M15, Granularity::H1, Granularity::D1], true)) {
            $this->error("Granularity [{$this->option('granularity')}] is not a candle interval (use m1|m5|m15|h1|d1).");

            return self::FAILURE;
        }

        $candidates = $resolver->candidates($this->argument('underlying'), $this->option('exchange'));
        if ($candidates->isEmpty()) {
            $this->warn("No listed futures contracts for {$this->argument('underlying')} on {$this->option('exchange')} — run instruments:sync first.");

            return self::SUCCESS;
        }

        $to = CarbonImmutable::now();
        $from = $to->subMonths((int) $this->option('months'));
        $window = new TimeWindow($from, $to, $granularity);

        $rows = [];
        foreach ($candidates as $contract) {
            $bars = $ingestor->ingest($contract, $granularity, $window);
            $rows[] = [$contract->symbol, (string) $contract->expiry_date, $bars];
        }

        $instrument = strtoupper($this->argument('underlying'));
        $continuous = $builder->build($instrument, $granularity, DataSource::SmartApiHistorical);

        $this->table(['Contract', 'Expiry', 'Bars'], $rows);
        $this->info("Continuous front-month: {$continuous} bars (read with contractExpiry='front').");

        return self::SUCCESS;
    }
}
