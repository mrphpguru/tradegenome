<?php

namespace App\Console\Commands;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Providers\SmartApiHistoricalProvider;
use App\Domain\Dataset\Services\CandleIngestor;
use App\Domain\Dataset\Services\FuturesContractResolver;
use App\Domain\MarketData\Models\InstrumentMaster;
use Illuminate\Support\Collection;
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
        {symbol : Trading symbol, or the underlying name when --front-month is set (e.g. CRUDEOIL)}
        {--exchange=NSE : SmartAPI exchange segment (NSE/NFO/BSE/MCX)}
        {--granularity=d1 : Dataset granularity (m1|m5|m15|h1|d1)}
        {--front-month : Resolve the nearest non-expired futures contract for the underlying (MCX/futures)}
        {--from= : Start date Y-m-d (default 30 days ago)}
        {--to= : End date Y-m-d (default today)}';

    protected $description = 'Backfill historical candles for an instrument into market_candles (Dataset Explorer).';

    public function handle(CandleIngestor $ingestor, FuturesContractResolver $resolver, SmartApiHistoricalProvider $provider): int
    {
        if ($this->option('front-month')) {
            $candidates = $resolver->candidates($this->argument('symbol'), $this->option('exchange'));
            if ($candidates->isEmpty()) {
                $this->error("No active futures contract for {$this->argument('symbol')} on {$this->option('exchange')} — run instruments:sync first.");

                return self::FAILURE;
            }
            // On MCX the nearest expiry has often rolled off (stale data), so pick the
            // contract whose data is most recent — the actually-traded one.
            $row = $this->mostActiveContract($candidates, $provider);
            if ($row === null) {
                $this->error("No candidate contract for {$this->argument('symbol')} has recent candle data.");

                return self::FAILURE;
            }
            $this->line("Active contract: {$row->symbol} (expiry {$row->expiry_date}).");
        } else {
            $row = InstrumentMaster::query()
                ->where('exchange', $this->option('exchange'))
                ->where('symbol', $this->argument('symbol'))
                ->first();

            if ($row === null) {
                $this->error("Instrument {$this->argument('symbol')} ({$this->option('exchange')}) not found — run instruments:sync first.");

                return self::FAILURE;
            }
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

        // Zero candles is a non-result, not a success: the feed delivered nothing. Surface it as a
        // failure so callers (forward:refresh-feed) flag a dry/feed-down window instead of a false
        // green "✓ refreshed". A genuinely empty window (holiday/no session) reports the same — which
        // is honest: nothing was ingested either way.
        if ($count === 0) {
            $this->warn("No candles returned for {$row->name} {$granularity->value} {$from->toDateString()} → {$to->toDateString()} — the feed delivered nothing (check the SmartAPI historical session/key, or the window has no trading data).");

            return self::FAILURE;
        }

        $this->info("Ingested {$count} candle(s); catalog refreshed.");

        return self::SUCCESS;
    }

    /**
     * Pick the contract with the most recent daily bar — the active one. Probes the last
     * ~20 days per candidate; ties resolve to the nearest expiry (candidates are ordered).
     *
     * @param  Collection<int, InstrumentMaster>  $candidates
     */
    private function mostActiveContract(Collection $candidates, SmartApiHistoricalProvider $provider): ?InstrumentMaster
    {
        $probe = new TimeWindow(CarbonImmutable::now()->subDays(20), CarbonImmutable::now(), Granularity::D1);

        $best = null;
        $bestTs = null;
        foreach ($candidates as $contract) {
            $bars = $provider->fetchCandles($contract, Granularity::D1, $probe);
            if ($bars === []) {
                continue;
            }
            $lastTs = $bars[array_key_last($bars)]->ts;
            if ($bestTs === null || $lastTs->greaterThan($bestTs)) {
                $best = $contract;
                $bestTs = $lastTs;
            }
        }

        return $best;
    }
}
