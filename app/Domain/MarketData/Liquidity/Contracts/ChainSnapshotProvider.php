<?php

namespace App\Domain\MarketData\Liquidity\Contracts;

use App\Domain\MarketData\Liquidity\DTOs\ChainLiquiditySnapshot;

/**
 * LE-1A · the seam that supplies an instrument's option-chain liquidity snapshot. Keeps
 * the engine decoupled from the chain source (and from OiMigrationView). Returns null
 * when the instrument has no chain — price-only instruments simply get no OI candidates.
 */
interface ChainSnapshotProvider
{
    public function forInstrument(string $symbol): ?ChainLiquiditySnapshot;
}
