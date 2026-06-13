<?php

namespace App\Domain\Validation\Enums;

/**
 * The nature of an influencer call (Validation context) — future-proofed so the same
 * registry holds a non-actionable "watch", an actionable trade, a teaching example, and a
 * position the influencer actually took. Only the value is stored; how each type is scored
 * is a later concern. Default is `trade` (the common, actionable case).
 */
enum CallType: string
{
    case Trade       = 'trade';        // actionable buy/sell recommendation
    case Watch       = 'watch';        // heads-up / on-watch, not actionable
    case Educational = 'educational';  // teaching example, not a recommendation
    case LiveTrade   = 'live_trade';   // a position the influencer actually took

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
