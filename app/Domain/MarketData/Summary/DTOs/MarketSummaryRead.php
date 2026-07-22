<?php

namespace App\Domain\MarketData\Summary\DTOs;

/**
 * The Market Summary card's read model — the five fields the Market Detail spec reserves.
 *
 * A summary of summaries: every value restates something an engine or an earlier read model
 * already produced. Nothing here analyses the market.
 */
final readonly class MarketSummaryRead
{
    public function __construct(
        public ?string $marketState,
        public ?string $structureHealth,
        public ?string $optionHealth,
        public ?string $volatility,
        public ?string $overallHealth,
        public ?string $asOf,
        public bool $hasData,
    ) {}

    public static function empty(): self
    {
        return new self(null, null, null, null, null, null, false);
    }
}
