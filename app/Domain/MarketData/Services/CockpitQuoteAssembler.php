<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\CockpitQuote;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\Liquidity\Services\LiquidityProfileRegistry;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;

/**
 * Builds the cockpit header quote: spot (last index/contract close), front-month future
 * (the option-chain future reference — the same price the markets cockpit headlines), and
 * the intraday change vs the session open. Derive-on-read; no storage. Both the page
 * composer (initial render) and the quote-poll endpoint use this one path.
 */
final class CockpitQuoteAssembler
{
    public function __construct(
        private readonly MarketDataProvider $provider,
        private readonly LiquidityProfileRegistry $registry,
        private readonly OptionChainMigration $chain,
    ) {}

    public function forSymbol(string $symbol, ?CarbonImmutable $asOf = null): CockpitQuote
    {
        $asOf ??= CarbonImmutable::now();
        $profile = $this->registry->for($symbol);

        $future = $this->chain->today($profile->symbol)?->futureRef;
        $future = $future !== null ? round((float) $future, 2) : null;

        $frontExpiry = $this->frontContractExpiry($profile->symbol, $asOf);

        $candles = $this->provider->getCandles(
            new MarketInstrument($profile->symbol, $profile->market),
            $asOf->subDays(3),
            $asOf,
            $profile->workingTimeframe,
        );
        $candles = array_values(array_filter($candles, static fn (Candle $c) => $c->timestamp->lte($asOf)));
        usort($candles, static fn (Candle $a, Candle $b) => $a->timestamp <=> $b->timestamp);

        if ($candles === []) {
            return new CockpitQuote($symbol, null, $future, null, null, null, $frontExpiry);
        }

        $last = $candles[count($candles) - 1];
        $spot = (float) $last->close;

        // Intraday change vs the open of the latest session present in the window.
        $session = array_values(array_filter($candles, static fn (Candle $c) => $c->timestamp->toDateString() === $last->timestamp->toDateString()));
        $open = (float) $session[0]->open;
        $change = $spot - $open;
        $pct = $open !== 0.0 ? $change / $open * 100 : null;

        return new CockpitQuote(
            symbol: $symbol,
            spot: round($spot, 2),
            future: $future,
            change: round($change, 2),
            pctChange: $pct !== null ? round($pct, 2) : null,
            asOf: $last->timestamp,
            futureExpiry: $frontExpiry,
        );
    }

    /** Front-month future contract's expiry label (cheap DB lookup), or null. */
    private function frontContractExpiry(string $name, CarbonImmutable $asOf): ?string
    {
        $row = InstrumentMaster::query()
            ->where('source', 'smartapi')
            ->where('name', $name)
            ->whereIn('instrument_type', ['FUTIDX', 'FUTCOM', 'FUTSTK'])
            ->whereDate('expiry_date', '>=', $asOf->toDateString())
            ->orderBy('expiry_date')
            ->first();

        return $row !== null ? CarbonImmutable::parse($row->expiry_date)->format('d M Y') : null;
    }
}
