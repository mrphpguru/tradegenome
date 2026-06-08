<?php

namespace App\Domain\MarketData\Contracts;

use App\Domain\MarketData\DTOs\MarketQuote;
use App\Domain\MarketData\Models\InstrumentMaster;

/**
 * Live-quote seam, separate from the historical-candle MarketDataProvider: live
 * data is a fundamentally different concern (Kotak supplies it; the candle provider
 * does not). Consumers (market watch, cockpit tiles) depend on this, never on a
 * broker API directly.
 */
interface MarketQuoteProvider
{
    /**
     * Live quotes for the given instrument-master rows, keyed by instrument id.
     *
     * @param  iterable<int, InstrumentMaster>  $instruments
     * @return array<int, MarketQuote>
     */
    public function quotesFor(iterable $instruments): array;
}
