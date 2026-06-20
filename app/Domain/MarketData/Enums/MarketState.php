<?php

namespace App\Domain\MarketData\Enums;

/**
 * MSE-1A · the canonical market-state tokens (system language — never shown to a
 * trader directly; MarketStatePresenter translates these). The MVP ships four
 * structural states plus the honest `Unknown` sentinel. Append-only contract:
 * snapshots, tests and `engineVersion` depend on these values not drifting. The
 * two `*_CANDIDATE` states are deliberately NOT here (Phase 2).
 */
enum MarketState: string
{
    case Trending    = 'trending';
    case RangeBound  = 'range_bound';
    case Expansion   = 'expansion';
    case Compression = 'compression';
    case Unknown     = 'unknown';

    /** True for a real structural read; false only for the sentinel. */
    public function isClassified(): bool
    {
        return $this !== self::Unknown;
    }
}
