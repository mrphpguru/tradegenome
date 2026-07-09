<?php

namespace App\Domain\MarketData\Structure\Enums;

/**
 * The direction a directional fact carries (docs/smc-engine-clasic/03 §2). Swings are directionless
 * (Neutral); BOS/OB/FVG etc. are bullish or bearish. Kept local to the Structure engine so the
 * platform is self-contained (distinct from the Validation-domain Direction used by the Lab DSL).
 */
enum Direction: string
{
    case Bullish = 'bullish';
    case Bearish = 'bearish';
    case Neutral = 'neutral';
}
