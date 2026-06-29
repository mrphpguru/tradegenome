<?php

namespace App\Domain\MarketData\Consumption;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetCoverage;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\DatasetSeries;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Services\InstrumentRegistry;

/**
 * The Consumption layer's single door onto canonical market data. Every feature — Strategy
 * Lab, Strategy Factory, Journal, Replay, MFE/MAE, Forward Testing, Charts, Scanner, AI —
 * should read through this, addressing data by canonical {@see Instrument} rather than by
 * a broker symbol string or a provider.
 *
 * P1 is additive and parity-preserving: this is a thin, identity-aware wrapper over the
 * existing {@see DatasetGateway}. It maps a canonical Instrument to the legacy
 * (instrument, contract_expiry) storage key and delegates, so it returns exactly the rows
 * the old readers did. No business logic changes; consumers migrate to it incrementally.
 */
final class MarketDataRepository
{
    public function __construct(
        private readonly DatasetGateway $gateway,
        private readonly InstrumentRegistry $registry,
    ) {}

    /** Candles for a canonical instrument over a window. Delegates to the proven reader. */
    public function candles(Instrument $instrument, TimeWindow $window, ?DataSource $source = null): DatasetSeries
    {
        $key = $this->registry->legacyStorageKey($instrument);

        return $this->gateway->read(new DatasetQuery(
            kind: DatasetKind::Candle,
            instrument: $key['instrument'],
            window: $window,
            source: $source,
            contractExpiry: $key['contract_expiry'],
        ));
    }

    /** Coverage for a canonical instrument over a window. */
    public function coverage(Instrument $instrument, TimeWindow $window, DataSource $source = DataSource::SmartApiHistorical): DatasetCoverage
    {
        $key = $this->registry->legacyStorageKey($instrument);

        return $this->gateway->coverage(
            new DatasetId(DatasetKind::Candle, $key['instrument'], $source, $window->granularity),
            $window,
        );
    }

    /** Precondition gate for backtest/replay: present and complete enough over the window? */
    public function has(
        Instrument $instrument,
        TimeWindow $window,
        DataSource $source = DataSource::SmartApiHistorical,
        float $minCompleteness = DatasetGateway::DEFAULT_MIN_COMPLETENESS,
    ): bool {
        $key = $this->registry->legacyStorageKey($instrument);

        return $this->gateway->has(DatasetKind::Candle, $key['instrument'], $window, $source, $minCompleteness);
    }
}
