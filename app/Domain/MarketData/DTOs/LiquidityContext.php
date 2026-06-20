<?php

namespace App\Domain\MarketData\DTOs;

/**
 * MSE-1A · RESERVED SEAM for LE-1 (Liquidity Engine). The Market State Engine is a
 * pure price-structure classifier and never becomes liquidity-aware. This empty DTO
 * only keeps MarketStateEngine::classify()'s signature stable so LE-1 can supply
 * liquidity later (consumed by OE-1, not by MSE). MVP passes null and ignores it —
 * do NOT add fields or read it here until LE-1 is designed.
 */
final readonly class LiquidityContext
{
    public function __construct()
    {
    }
}
