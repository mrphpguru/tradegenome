<?php

namespace App\Domain\Dataset\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\Dataset\Providers\SmartApiHistoricalProvider;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;

/**
 * The single writer of market_candles (Dataset Explorer, Phase 5). Fetches bars via the
 * SmartApiHistoricalProvider and idempotently upserts them (append-only store; re-running
 * a window never duplicates). After ingest it registers/refreshes the candle dataset in
 * the catalog so coverage reflects the new bars. No analytics — market facts only.
 */
final class CandleIngestor
{
    public function __construct(
        private readonly SmartApiHistoricalProvider $provider,
        private readonly DatasetRegistrar $registrar,
    ) {}

    /** @return int bars upserted */
    public function ingest(InstrumentMaster $row, Granularity $granularity, TimeWindow $window): int
    {
        $bars = $this->provider->fetchCandles($row, $granularity, $window);

        $instrument = strtoupper((string) $row->name);
        $segment = $this->segment((string) $row->exchange);
        $expiry = $row->expiry_date ? CarbonImmutable::parse($row->expiry_date)->toDateString() : '';
        $source = DataSource::SmartApiHistorical;

        foreach ($bars as $bar) {
            /** @var Bar $bar */
            MarketCandle::updateOrCreate(
                [
                    'instrument' => $instrument,
                    'granularity' => $granularity->value,
                    'source' => $source->value,
                    'contract_expiry' => $expiry,
                    'ts' => $bar->ts,
                ],
                [
                    'segment' => $segment,
                    'open' => $bar->open,
                    'high' => $bar->high,
                    'low' => $bar->low,
                    'close' => $bar->close,
                    'volume' => $bar->volume,
                    'oi' => $bar->oi,
                ],
            );
        }

        $this->registrar->register(new DatasetId(DatasetKind::Candle, $instrument, $source, $granularity));

        return count($bars);
    }

    /** Normalize a SmartAPI exch_seg (NSE/NFO/MCX/…) to a Segment value the coverage scanner understands. */
    private function segment(string $exchange): string
    {
        return match (strtoupper($exchange)) {
            'MCX'        => 'mcx_fo',
            'BSE', 'BFO' => 'bse_fo',
            default      => 'nse_fo', // NSE / NFO / CDS
        };
    }
}
