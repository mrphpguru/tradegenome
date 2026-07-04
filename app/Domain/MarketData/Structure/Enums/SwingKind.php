<?php

namespace App\Domain\MarketData\Structure\Enums;

/**
 * A swing pivot is either a local high (peak) or a local low (trough) — Layer 1 of the classic
 * candle-SMC Structure engine (docs/smc-engine-clasic/00_ARCHITECTURE.md §3).
 */
enum SwingKind: string
{
    case High = 'high';
    case Low = 'low';
}
