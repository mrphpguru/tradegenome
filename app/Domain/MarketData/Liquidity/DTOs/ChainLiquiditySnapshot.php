<?php

namespace App\Domain\MarketData\Liquidity\DTOs;

use Carbon\CarbonImmutable;

/**
 * LE-1A Step 2 · the narrow option-chain read-model the liquidity inputs layer needs —
 * raw OI walls and wall migrations only, nothing else from the chain. A Step-7 adapter
 * builds this from the full `OiMigrationView` (resistanceByOi → callWalls, supportByOi →
 * putWalls, structure call/put `WallMigration` → migrations); keeping LE behind this
 * thin shape decouples it from the 22-field chain view and keeps Step 2 deterministic
 * and trivially testable. Optional — absent for instruments with no chain.
 *
 * @param array<int, array{strike: float, oi: int}>                              $callWalls
 * @param array<int, array{strike: float, oi: int}>                              $putWalls
 * @param array<int, array{side: string, from: float, to: float, shift: float}>  $migrations
 */
final readonly class ChainLiquiditySnapshot
{
    /**
     * @param array<int, array{strike: float, oi: int}> $callWalls
     * @param array<int, array{strike: float, oi: int}> $putWalls
     * @param array<int, array{side: string, from: float, to: float, shift: float}> $migrations
     */
    public function __construct(
        public CarbonImmutable $capturedAt,
        public array $callWalls = [],
        public array $putWalls = [],
        public array $migrations = [],
    ) {}
}
