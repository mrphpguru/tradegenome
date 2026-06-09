<?php

namespace App\Domain\MarketData\Contracts;

use App\Domain\MarketData\DTOs\MarketQuote;

/**
 * Quotes for instruments NOT on the broker feed (DXY, USD-INR) — sourced from an
 * external vendor. Separate seam from MarketQuoteProvider (which is keyed by the
 * instrument master); these symbols never enter the master.
 */
interface ExternalQuoteProvider
{
    /**
     * @param  array<int, string>  $symbols  vendor symbols, e.g. ['DXY', 'USD/INR']
     * @return array<string, MarketQuote>  keyed by the requested symbol
     */
    public function quotes(array $symbols): array;
}
