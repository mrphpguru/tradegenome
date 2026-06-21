<?php

namespace App\Domain\MarketData\Liquidity\Detectors;

use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;

/** LE-1A Step 3 · Round Numbers → LiquidityZone candidates (one per round level). */
final class RoundNumberDetector extends AbstractPriceLiquidityDetector
{
    public function source(): LiquiditySourceType
    {
        return LiquiditySourceType::RoundNumber;
    }
}
