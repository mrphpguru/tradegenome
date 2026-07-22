<?php

namespace App\Domain\MarketData\Opportunity\DTOs;

/**
 * The Opportunity card's read model — the five fields the Market Detail spec reserves.
 *
 * It answers "is there a trade worth preparing for?", never "should I buy?". There is no
 * buy/sell field here by construction, and none can be added without changing this DTO.
 */
final readonly class OpportunityCardRead
{
    public function __construct(
        public string $setup,           // never null — "No qualified setup" when there is none
        public ?string $stage,
        public ?string $reliability,
        public ?string $currentStatus,
        public ?string $missingEvidence,
        public ?string $asOf,
        public bool $qualified,
    ) {}

    /** The honest empty state the spec mandates: say there is no setup rather than force one. */
    public static function none(?string $status = null, ?string $missing = null, ?string $asOf = null): self
    {
        return new self(CanonicalSetup::NONE, 'Idle', null, $status, $missing, $asOf, false);
    }
}
