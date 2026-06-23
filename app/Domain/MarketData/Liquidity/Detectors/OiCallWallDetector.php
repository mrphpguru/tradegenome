<?php

namespace App\Domain\MarketData\Liquidity\Detectors;

use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;

/** LE-1A Step 4 · OI Call Wall → LiquidityZone candidate (carries OI size in metadata). */
final class OiCallWallDetector extends AbstractOiLiquidityDetector
{
    public function source(): LiquiditySourceType
    {
        return LiquiditySourceType::OiCallWall;
    }
}
