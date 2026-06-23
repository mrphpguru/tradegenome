<?php

namespace App\Domain\MarketData\Enums;

/**
 * Direction attribute for a market state. `Trending` carries Up/Down; the
 * volatility states (Expansion/Compression) and RangeBound carry None.
 */
enum StateDirection: string
{
    case Up   = 'up';
    case Down = 'down';
    case None = 'none';

    public function isDirectional(): bool
    {
        return $this === self::Up || $this === self::Down;
    }

    /** Mirror direction (Up↔Down, None→None). Used by the Phase-2 candidate states. */
    public function opposite(): self
    {
        return match ($this) {
            self::Up   => self::Down,
            self::Down => self::Up,
            self::None => self::None,
        };
    }
}
