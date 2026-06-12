<?php

namespace App\Console\Commands;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Services\CandleIngestor;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Dataset Explorer — Phase 5. Backfills historical candles for one instrument into
 * market_candles via SmartAPI, then refreshes its catalog coverage. Idempotent —
 * re-running a window upserts. Resolve the instrument explicitly (symbol + exchange),
 * mirroring smartapi:probe-candles.
 */
class IngestCandlesCommand extends Command
{
    protected $signature = 'dataset:ingest-candles
        {symbol : Instrument-master trading symbol (e.g. RELIANCE-EQ, Nifty 50)}
        {--exchange=NSE : SmartAPI exchange segment (NSE/NFO/BSE/MCX)}
        {--granularity=d1 : Dataset granularity (m1|m5|m15|h1|d1)}
        {--from= : Start date Y-m-d (default 30 days ago)}
        {--to= : End date Y-m-d (default today)}';

    protected $description = 'Backfill historical candles for an instrument into market_candles (Dataset Explorer).';

    public function handle(CandleIngestor $ingestor): int
    {
        $row = InstrumentMaster::query()
            ->where('exchange', $this->option('exchange'))
            ->where('symbol', $this->argument('symbol'))
            ->first();

        if ($row === null) {
            $this->error("Instrument {$this->argument('symbol')} ({$this->option('exchange')}) not found — run instruments:sync first.");

            return self::FAILURE;
        }

        $granularity = Granularity::tryFrom((string) $this->option('granularity'));
        if ($granularity === null || ! in_array($granularity, [Granularity::M1, Granularity::M5, Granularity::M15, Granularity::H1, Granularity::D1], true)) {
            $this->error("Granularity [{$this->option('granularity')}] is not a candle interval (use m1|m5|m15|h1|d1).");

            return self::FAILURE;
        }

        $to = $this->option('to') ? CarbonImmutable::parse($this->option('to')) : CarbonImmutable::now();
        $from = $this->option('from') ? CarbonImmutable::parse($this->option('from')) : $to->subDays(30);
        $window = new TimeWindow($from, $to, $granularity);

        $this->line("Ingesting {$granularity->value} candles for {$row->name} ({$row->exchange}) {$from->toDateString()} → {$to->toDateString()}…");

        try {
            $count = $ingestor->ingest($row, $granularity, $window);
        } catch (Throwable $e) {
            $this->error('Ingest failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Ingested {$count} candle(s); catalog refreshed.");

        return self::SUCCESS;
    }
}
