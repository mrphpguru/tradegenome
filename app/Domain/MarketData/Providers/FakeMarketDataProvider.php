<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;

/**
 * Placeholder provider until a real candle source lands (KN-2 / SmartAPI). Bound
 * as the default so the app boots and MFE/MAE degrades gracefully to null in the
 * absence of data. Tests seed it with candles to exercise the analyzer end-to-end.
 */
final class FakeMarketDataProvider implements MarketDataProvider
{
    /** @param array<int, Candle> $candles */
    public function __construct(private array $candles = []) {}

    public function getCandles(
        MarketInstrument $instrument,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Timeframe $timeframe,
    ): array {
        return array_values(array_filter(
            $this->candles,
            fn (Candle $c) => $c->timestamp->gte($from) && $c->timestamp->lte($to),
        ));
    }

    public function candlesForRow(
        InstrumentMaster $row,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Timeframe $timeframe,
    ): array {
        // The fake holds a single seeded series; reuse it for any row.
        return array_values(array_filter(
            $this->candles,
            fn (Candle $c) => $c->timestamp->gte($from) && $c->timestamp->lte($to),
        ));
    }
}
