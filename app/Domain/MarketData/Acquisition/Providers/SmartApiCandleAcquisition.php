<?php

namespace App\Domain\MarketData\Acquisition\Providers;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\Dataset\Services\CandleIngestor;
use App\Domain\MarketData\Acquisition\Contracts\CandleAcquisition;
use App\Domain\MarketData\Acquisition\DTOs\SyncCounts;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Provider\Services\ProviderInstrumentResolver;

/**
 * SmartAPI implementation of the candle acquisition port. Resolves the canonical instrument to
 * its SmartAPI scrip (via the provider↔instrument map — the only place tokens live), then reuses
 * the existing canonical writer ({@see CandleIngestor}: fetch via SmartApiHistoricalProvider +
 * idempotent upsert + instrument_id stamping). Counts are measured from the stored-row delta in
 * the window, so the engine gets precise inserted/updated accounting without changing the writer.
 */
final class SmartApiCandleAcquisition implements CandleAcquisition
{
    public function __construct(
        private readonly ProviderInstrumentResolver $tokens,
        private readonly CandleIngestor $ingestor,
    ) {}

    public function provider(): string
    {
        return 'smartapi';
    }

    public function supports(Instrument $instrument, Granularity $granularity): bool
    {
        return $this->scripFor($instrument) !== null;
    }

    public function acquire(Instrument $instrument, Granularity $granularity, TimeWindow $window): SyncCounts
    {
        $row = $this->scripFor($instrument);
        if ($row === null) {
            return SyncCounts::zero();
        }

        $key = strtoupper((string) $row->name);
        $before = $this->countIn($key, $granularity, $window);
        $fetched = $this->ingestor->ingest($row, $granularity, $window); // bars upserted (idempotent)
        $after = $this->countIn($key, $granularity, $window);

        $inserted = max(0, $after - $before);

        return new SyncCounts(
            fetched: $fetched,
            inserted: $inserted,
            updated: max(0, $fetched - $inserted), // re-upserted existing rows ("duplicates")
        );
    }

    /** The SmartAPI scrip behind a canonical instrument, via the token map. */
    private function scripFor(Instrument $instrument): ?InstrumentMaster
    {
        $map = $this->tokens->tokenFor($instrument, 'smartapi');
        if ($map === null) {
            return null;
        }

        return InstrumentMaster::query()
            ->where('source', 'smartapi')
            ->where('instrument_token', $map->provider_token)
            ->first();
    }

    private function countIn(string $instrument, Granularity $granularity, TimeWindow $window): int
    {
        return MarketCandle::query()
            ->where('instrument', $instrument)
            ->where('granularity', $granularity->value)
            ->whereBetween('ts', [$window->from, $window->to])
            ->count();
    }
}
