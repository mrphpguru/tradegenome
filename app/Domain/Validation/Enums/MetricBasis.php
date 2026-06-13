<?php

namespace App\Domain\Validation\Enums;

/**
 * The basis a strategy/influencer's metrics are expressed in (Validation context).
 * R-multiples when a stop exists (per call/strategy), else percentage returns — every
 * surfaced metric is labelled with its basis so the two are never silently mixed.
 */
enum MetricBasis: string
{
    case RMultiple = 'r_multiple';
    case Percent   = 'percent';

    public function symbol(): string
    {
        return $this === self::RMultiple ? 'R' : '%';
    }

    public function label(): string
    {
        return $this === self::RMultiple ? 'R-multiple' : 'Percent';
    }
}
