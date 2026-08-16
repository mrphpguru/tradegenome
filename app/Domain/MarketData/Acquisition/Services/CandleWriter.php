<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\Dataset\Services\DatasetRegistrar;
use App\Domain\MarketData\Acquisition\DTOs\SyncCounts;
use App\Domain\MarketData\Identity\Models\Instrument;

/**
 * The shared canonical candle writer (storage layer). Any provider adapter hands it normalized
 * {@see Bar}s for a canonical {@see Instrument} + source; it idempotently upserts them into
 * market_candles, stamps instrument_id, derives the segment + contract label from identity, and
 * refreshes the dataset catalog. Returns precise inserted/updated accounting. One write path for
 * every provider — providers only fetch+normalize; storage persists here.
 */
final class CandleWriter
{
    public function __construct(private readonly DatasetRegistrar $registrar) {}

    /**
     * @param  Bar[]  $bars
     */
    public function write(Instrument $instrument, Granularity $granularity, DataSource $source, array $bars): SyncCounts
    {
        $instrumentKey = strtoupper((string) ($instrument->underlying?->symbol ?? $instrument->symbol));
        $segment = strtolower((string) ($instrument->segment?->code ?? 'unknown'));
        $contractExpiry = match ($instrument->kind) {
            Instrument::KIND_CONTINUOUS_FUTURE => 'front',
            Instrument::KIND_FUTURE => optional($instrument->expiry_date)->toDateString() ?? '',
            default => '', // index / spot / equity
        };

        LegacyCandleWriteGuard::check('CandleWriter');

        $counts = SyncCounts::zero();
        foreach ($bars as $bar) {
            /** @var Bar $bar */
            // Canonical identity (Market Data v1 §5A): ONE candle per
            // (instrument, granularity, contract_expiry, ts). `source` is provenance, written as an
            // attribute — not part of the match — so a second provider updates this row in place
            // rather than inserting a parallel series. (The grade-guarded merge / lifecycle policy
            // lands with the multi-source writers in Steps 4–5; today candles are single-source.)
            $candle = MarketCandle::updateOrCreate(
                [
                    'instrument' => $instrumentKey, 'granularity' => $granularity->value,
                    'contract_expiry' => $contractExpiry, 'ts' => $bar->ts,
                ],
                [
                    'source' => $source->value,
                    'segment' => $segment, 'instrument_id' => $instrument->id,
                    'open' => $bar->open, 'high' => $bar->high, 'low' => $bar->low, 'close' => $bar->close,
                    'volume' => $bar->volume, 'oi' => $bar->oi,
                    // Phase 1 (F2) — derived from the SAME instant as `ts`, correctly converted.
                    // `ts` itself is left untouched (legacy IST-labeled convention, unchanged) —
                    // ->utc() only affects this new column. Safe/idempotent for any provider whose
                    // Bar->ts is already genuinely UTC (a no-op there).
                    'ts_utc' => $bar->ts->utc(),
                ],
            );
            $counts = $counts->plus(new SyncCounts(
                fetched: 1,
                inserted: $candle->wasRecentlyCreated ? 1 : 0,
                updated: $candle->wasRecentlyCreated ? 0 : 1,
            ));
        }

        if ($bars !== []) {
            $this->registrar->register(new DatasetId(DatasetKind::Candle, $instrumentKey, $source, $granularity));
        }

        return $counts;
    }
}
