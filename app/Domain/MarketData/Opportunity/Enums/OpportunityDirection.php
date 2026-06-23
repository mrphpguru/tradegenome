<?php

namespace App\Domain\MarketData\Opportunity\Enums;

/**
 * OE-1 · the directional lean of an opportunity. Concrete and displayable —
 * with-trend / counter-trend reasoning is resolved to one of these by the catalog
 * matcher, so the card never has to interpret an abstract token. Speaks the same
 * Bullish / Bearish / Neutral vocabulary the cockpit already uses.
 */
enum OpportunityDirection: string
{
    case Bull    = 'bull';
    case Bear    = 'bear';
    case Neutral = 'neutral';

    /** Trader-facing word for the card. */
    public function label(): string
    {
        return match ($this) {
            self::Bull    => 'Bullish',
            self::Bear    => 'Bearish',
            self::Neutral => 'Neutral',
        };
    }
}
