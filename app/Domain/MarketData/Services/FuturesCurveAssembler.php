<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\FuturesContractQuote;
use App\Domain\MarketData\DTOs\FuturesCurve;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Liquidity\Services\LiquidityProfileRegistry;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;

/**
 * Builds the futures curve for an instrument: spot plus each upcoming contract (front
 * month first) with its basis to spot. Spot is the symbol's canonical price (the index
 * level for an index, the front future for a commodity); each contract's price is its
 * last daily close, fetched by its full contract symbol. Derive-on-read; on-demand only
 * (one candle read per contract), so it is fetched when the panel opens, never polled.
 */
final class FuturesCurveAssembler
{
    /** Future instrument types across asset classes. */
    private const FUTURE_TYPES = ['FUTIDX', 'FUTCOM', 'FUTSTK'];

    private const MAX_CONTRACTS = 8;

    public function __construct(
        private readonly MarketDataProvider $provider,
        private readonly LiquidityProfileRegistry $registry,
    ) {}

    public function forSymbol(string $symbol, ?CarbonImmutable $asOf = null): FuturesCurve
    {
        $asOf ??= CarbonImmutable::now();
        $profile = $this->registry->for($symbol);

        $spot = $this->lastClose($profile->symbol, $profile->market, $asOf);

        $contracts = [];
        foreach ($this->upcomingContracts($profile->symbol, $asOf) as $row) {
            $price = $this->lastCloseForRow($row, $asOf); // by the contract's own exchange + token
            $basis = ($price !== null && $spot !== null) ? round($price - $spot, 2) : null;
            $basisPct = ($basis !== null && $spot && $spot !== 0.0) ? round($basis / $spot * 100, 2) : null;

            $contracts[] = new FuturesContractQuote(
                symbol: $row->symbol,
                expiry: CarbonImmutable::parse($row->expiry_date),
                price: $price,
                basis: $basis,
                basisPct: $basisPct,
            );
        }

        return new FuturesCurve($symbol, $spot, $contracts);
    }

    /** @return \Illuminate\Support\Collection<int, InstrumentMaster> */
    private function upcomingContracts(string $name, CarbonImmutable $asOf): \Illuminate\Support\Collection
    {
        return InstrumentMaster::query()
            ->where('source', 'smartapi')
            ->where('name', $name)
            ->whereIn('instrument_type', self::FUTURE_TYPES)
            ->whereDate('expiry_date', '>=', $asOf->toDateString())
            ->orderBy('expiry_date')
            ->limit(self::MAX_CONTRACTS)
            ->get();
    }

    private function lastClose(string $symbol, Market $market, CarbonImmutable $asOf): ?float
    {
        try {
            $candles = $this->provider->getCandles(new MarketInstrument($symbol, $market), $asOf->subDays(6), $asOf, Timeframe::D1);
        } catch (\Throwable) {
            return null;
        }

        return $this->closeOf($candles, $asOf);
    }

    private function lastCloseForRow(InstrumentMaster $row, CarbonImmutable $asOf): ?float
    {
        try {
            $candles = $this->provider->candlesForRow($row, $asOf->subDays(6), $asOf, Timeframe::D1);
        } catch (\Throwable) {
            return null; // a single illiquid/expired contract must not break the curve
        }

        return $this->closeOf($candles, $asOf);
    }

    /**
     * @param array<int, Candle> $candles
     */
    private function closeOf(array $candles, CarbonImmutable $asOf): ?float
    {
        $candles = array_values(array_filter($candles, static fn (Candle $c) => $c->timestamp->lte($asOf)));
        if ($candles === []) {
            return null;
        }
        usort($candles, static fn (Candle $a, Candle $b) => $a->timestamp <=> $b->timestamp);

        return round((float) $candles[count($candles) - 1]->close, 2);
    }
}
