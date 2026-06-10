<?php

namespace App\Domain\MarketData\DTOs;

/**
 * One row of the Market Cockpit: a tracked instrument with its live price (quoted
 * via the front-month future for index/commodity underlyings), optional PCR bands,
 * and optional breadth. `note` carries any honesty caveat (proxy / substitute /
 * pending feed). A null quote means "not reachable right now" — render as "—".
 */
final readonly class CockpitInstrument
{
    public function __construct(
        public string $key,
        public string $label,
        public string $kind,            // index | commodity | fx
        public ?string $contractSymbol, // front-month contract shown for price
        public ?MarketQuote $quote,
        public ?ChainSummary $chain,
        public ?Breadth $breadth,
        public ?string $note = null,
        public string $pricePrefix = '',  // e.g. '$' when the price has been converted to USD
    ) {}
}
