<?php

namespace App\Domain\MarketData\Liquidity\Contracts;

use App\Domain\MarketData\Liquidity\DTOs\ChainLiquiditySnapshot;
use Carbon\CarbonImmutable;

/**
 * LE-1A · the seam that supplies an instrument's option-chain liquidity snapshot. Keeps
 * the engine decoupled from the chain source (and from OiMigrationView). Returns null
 * when the instrument has no chain — price-only instruments simply get no OI candidates.
 *
 * LE-1B · `asOf` is the candle timestamp being analyzed; the provider returns the chain
 * capture aligned to that moment (not "latest available"), so OI walls are positioned
 * against the right spot price.
 */
interface ChainSnapshotProvider
{
    public function forInstrument(string $symbol, CarbonImmutable $asOf): ?ChainLiquiditySnapshot;
}
