<?php

namespace App\Domain\MarketData\Opportunity\Enums;

/**
 * OE-1 · the lifecycle stage of an opportunity (system language — OpportunityPresenter
 * translates these for the card's lifecycle bar). Forward order is
 * Forming → Confirmed → Active → Expiring → Invalidated; `invalidates` can fire from
 * any stage. Append-only contract: the Setup Lifecycle bar depends on these values.
 */
enum OpportunityStage: string
{
    case Forming     = 'forming';
    case Confirmed   = 'confirmed';
    case Active      = 'active';
    case Expiring    = 'expiring';
    case Invalidated = 'invalidated';

    /** Position of the stage on the lifecycle bar (0-based), for "is past" rendering. */
    public function order(): int
    {
        return match ($this) {
            self::Forming     => 0,
            self::Confirmed   => 1,
            self::Active      => 2,
            self::Expiring    => 3,
            self::Invalidated => 4,
        };
    }
}
