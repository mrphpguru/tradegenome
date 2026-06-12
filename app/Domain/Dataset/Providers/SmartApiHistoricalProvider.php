<?php

namespace App\Domain\Dataset\Providers;

use App\Domain\Dataset\Contracts\DatasetProvider;
use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\SmartApiMarketDataProvider;
use InvalidArgumentException;

/**
 * Ingest side of the Dataset Explorer candle pipeline (Phase 5). Fetches historical
 * OHLCV from SmartAPI and normalizes it into Dataset `Bar` DTOs. It wraps the MFE-2
 * SmartApiMarketDataProvider (which already logs in with the Historical Data app key and
 * memoizes the jwt) rather than duplicating auth. Fetch-and-map only — persistence is the
 * ingest command's job; this provider never writes.
 */
final class SmartApiHistoricalProvider implements DatasetProvider
{
    public function __construct(private readonly SmartApiMarketDataProvider $smartApi) {}

    public function source(): DataSource
    {
        return DataSource::SmartApiHistorical;
    }

    /**
     * DatasetProvider seam: resolve an instrument by name and fetch its bars. The ingest
     * command prefers fetchCandles() with an explicit, already-resolved row.
     *
     * @return Bar[]
     */
    public function fetch(string $instrument, TimeWindow $window): iterable
    {
        $row = $this->resolveRow($instrument);

        return $row === null ? [] : $this->fetchCandles($row, $window->granularity, $window);
    }

    /**
     * Fetch candles for a known instrument-master row at a granularity over a window.
     *
     * @return Bar[]
     */
    public function fetchCandles(InstrumentMaster $row, Granularity $granularity, TimeWindow $window): array
    {
        $candles = $this->smartApi->candlesForRow(
            $row,
            $window->from,
            $window->to,
            $this->timeframe($granularity),
        );

        return array_map(fn (Candle $c) => new Bar(
            ts: $c->timestamp,
            open: (float) $c->open,
            high: (float) $c->high,
            low: (float) $c->low,
            close: (float) $c->close,
            volume: $c->volume !== null ? (float) $c->volume : null,
            oi: null, // getCandleData carries no open interest
        ), $candles);
    }

    private function resolveRow(string $instrument): ?InstrumentMaster
    {
        return InstrumentMaster::query()
            ->where('name', strtoupper($instrument))
            ->orderByRaw('expiry_date is null desc') // prefer index/spot (no expiry)
            ->orderBy('expiry_date')                 // else the nearest contract
            ->first();
    }

    private function timeframe(Granularity $granularity): Timeframe
    {
        return match ($granularity) {
            Granularity::M1  => Timeframe::M1,
            Granularity::M3  => Timeframe::M3,
            Granularity::M5  => Timeframe::M5,
            Granularity::M15 => Timeframe::M15,
            Granularity::H1  => Timeframe::H1,
            Granularity::D1  => Timeframe::D1,
            default          => throw new InvalidArgumentException("Granularity [{$granularity->value}] is not a candle interval."),
        };
    }
}
