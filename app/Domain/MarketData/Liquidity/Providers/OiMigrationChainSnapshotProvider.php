<?php

namespace App\Domain\MarketData\Liquidity\Providers;

use App\Domain\MarketData\Liquidity\Contracts\ChainSnapshotProvider;
use App\Domain\MarketData\Liquidity\DTOs\ChainLiquiditySnapshot;
use App\Domain\MarketData\Services\OptionChainMigration;

/**
 * LE-1A · the production chain-snapshot provider — pulls today's OI-migration view and
 * adapts it to LE's narrow ChainLiquiditySnapshot. Returns null when no chain is
 * captured for the instrument (price-only path). Sourcing only — no liquidity logic.
 */
final class OiMigrationChainSnapshotProvider implements ChainSnapshotProvider
{
    public function __construct(
        private readonly OptionChainMigration $migration,
    ) {}

    public function forInstrument(string $symbol): ?ChainLiquiditySnapshot
    {
        $view = $this->migration->today($symbol);

        return $view === null ? null : ChainLiquiditySnapshot::fromMigrationView($view);
    }
}
