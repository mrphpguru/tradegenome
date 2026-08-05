<?php

namespace App\Domain\Dataset\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Enums\Segment;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\Dataset\Providers\SmartApiHistoricalProvider;
use App\Domain\MarketData\Acquisition\Services\LegacyCandleWriteGuard;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Provider\Services\ProviderInstrumentResolver;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The single writer of market_candles (Dataset Explorer, Phase 5). Fetches bars via the
 * SmartApiHistoricalProvider and idempotently upserts them (append-only store; re-running
 * a window never duplicates). After ingest it registers/refreshes the candle dataset in
 * the catalog so coverage reflects the new bars. No analytics — market facts only.
 *
 * As the single writer it also stamps the canonical instrument_id (resolved via the Provider
 * context's token→instrument map), so every bar — historical backfill AND daily continuation —
 * carries identity. Resolution is best-effort: an unmapped contract (e.g. a freshly-rolled
 * future not yet in the map) writes a null id and is picked up on the next identity refresh,
 * never blocking ingest.
 */
final class CandleIngestor
{
    public function __construct(
        private readonly SmartApiHistoricalProvider $provider,
        private readonly DatasetRegistrar $registrar,
        private readonly ProviderInstrumentResolver $instruments,
    ) {}

    /** @return int bars upserted */
    public function ingest(InstrumentMaster $row, Granularity $granularity, TimeWindow $window): int
    {
        $instrument = strtoupper((string) $row->name);
        $segment = $this->segment((string) $row->exchange);
        $expiry = $row->expiry_date ? CarbonImmutable::parse($row->expiry_date)->toDateString() : '';
        $source = DataSource::SmartApiHistorical;
        $instrumentId = $this->instruments->instrumentFor((string) $row->source, (string) $row->instrument_token)?->id;

        $count = 0;
        // Chunk the window under SmartAPI's per-request day cap for the interval, so a
        // months-long intraday backfill isn't silently truncated to one request's worth.
        foreach ($this->chunkWindow($window, $granularity) as $chunk) {
            foreach ($this->provider->fetchCandles($row, $granularity, $chunk) as $bar) {
                /** @var Bar $bar */
                $values = [
                    'segment' => $segment,
                    'open' => $bar->open,
                    'high' => $bar->high,
                    'low' => $bar->low,
                    'close' => $bar->close,
                    'volume' => $bar->volume,
                    'oi' => $bar->oi,
                    'ts_utc' => $bar->ts->utc(),   // Phase 1 (F2) — see CandleWriter for the rationale
                ];
                // Stamp identity only when resolvable — never null-overwrite a previously-set id.
                if ($instrumentId !== null) {
                    $values['instrument_id'] = $instrumentId;
                }

                LegacyCandleWriteGuard::check('CandleIngestor');
                MarketCandle::updateOrCreate(
                    [
                        'instrument' => $instrument,
                        'granularity' => $granularity->value,
                        'source' => $source->value,
                        'contract_expiry' => $expiry,
                        'ts' => $bar->ts,
                    ],
                    $values,
                );
                $count++;
            }
        }

        $this->registrar->register(new DatasetId(DatasetKind::Candle, $instrument, $source, $granularity));

        return $count;
    }

    /**
     * Split a window into sub-windows no longer than SmartAPI's per-request day cap for the
     * interval (m1≈30d, m5≈100d, m15≈200d, h1≈400d, d1≈2000d). Boundary days overlap by one
     * and dedup on the unique key.
     *
     * @return TimeWindow[]
     */
    private function chunkWindow(TimeWindow $window, Granularity $granularity): array
    {
        $maxDays = match ($granularity) {
            Granularity::M1  => 30,
            Granularity::M5  => 100,
            Granularity::M15 => 200,
            Granularity::H1  => 400,
            default          => 2000, // d1
        };

        $chunks = [];
        $start = $window->from;
        do {
            $end = $start->addDays($maxDays)->greaterThan($window->to) ? $window->to : $start->addDays($maxDays);
            $chunks[] = new TimeWindow($start, $end, $granularity);
            $start = $end;
        } while ($start->lessThan($window->to));

        return $chunks;
    }

    /** Normalize a SmartAPI exch_seg (NSE/NFO/MCX/CDS/…) to a Segment value; reject the unknown. */
    private function segment(string $exchange): string
    {
        $segment = Segment::fromExchange($exchange);
        if ($segment === null) {
            throw new InvalidArgumentException("Unsupported exchange [{$exchange}] for candle ingest — add it to Segment::fromExchange + MarketSession.");
        }

        return $segment->value;
    }
}
