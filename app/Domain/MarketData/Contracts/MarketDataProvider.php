<?php

namespace App\Domain\MarketData\Contracts;

use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;

/**
 * The market-data seam. Backtesting, scanners, analytics, and MFE/MAE depend on
 * THIS — never on a broker API directly (marketdataarchitecture.md MD-2). The
 * first consumer (MFE/MAE) needs only historical candles for a bounded window.
 */
interface MarketDataProvider
{
    /**
     * Historical candles for an instrument over [from, to], ascending by timestamp.
     * Returns an empty array when the provider has no data for the window — callers
     * must treat that as "not available", not an error.
     *
     * @return array<int, Candle>
     */
    public function getCandles(
        MarketInstrument $instrument,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Timeframe $timeframe,
    ): array;

    /**
     * Historical candles for an already-resolved instrument-master row (exchange + token
     * known), bypassing symbol resolution. Used when the caller has the exact contract
     * (e.g. a specific futures expiry on its own exchange). Same window semantics.
     *
     * @return array<int, Candle>
     */
    public function candlesForRow(
        InstrumentMaster $row,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Timeframe $timeframe,
    ): array;
}
