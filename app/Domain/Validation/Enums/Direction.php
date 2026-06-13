<?php

namespace App\Domain\Validation\Enums;

/**
 * The directional thesis of a strategy signal or an influencer call (Validation context).
 */
enum Direction: string
{
    case Bull = 'bull';
    case Bear = 'bear';

    /** +1 for a long thesis, -1 for a short — used when scoring realized moves. */
    public function sign(): int
    {
        return $this === self::Bull ? 1 : -1;
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
