<?php

namespace App\Domain\MarketData\Liquidity\Providers;

use App\Domain\MarketData\Context\InstrumentContextResolver;
use App\Domain\MarketData\Liquidity\Contracts\ChainSnapshotProvider;
use App\Domain\MarketData\Liquidity\DTOs\ChainLiquiditySnapshot;
use App\Domain\MarketData\Services\OptionChainMigration;
use Carbon\CarbonImmutable;

/**
 * LE-1A/1B · the production chain-snapshot provider — adapts an OI-migration view to LE's
 * narrow ChainLiquiditySnapshot. Returns null when no chain is captured (price-only path).
 *
 * LE-1B time alignment: instead of "latest available", it picks the capture **at or before
 * the candle `asOf`** (the latest such capture — point-in-time correct, no look-ahead). If
 * no capture precedes `asOf` (e.g. analyzing a moment earlier than the first capture), it
 * falls back to the **earliest** capture so a chart still gets OI context. This keeps OI
 * walls priced against the spot of the moment being analyzed, not a later session.
 */
final class OiMigrationChainSnapshotProvider implements ChainSnapshotProvider
{
    public function __construct(
        private readonly OptionChainMigration $migration,
        private readonly InstrumentContextResolver $context,
    ) {}

    public function forInstrument(string $symbol, ?CarbonImmutable $asOf = null): ?ChainLiquiditySnapshot
    {
        // Resolve through the shared context, not an independent capture query. On the live page
        // ($asOf null) this joins the exact context Header and Option Structure read, so the
        // Liquidity card is priced off the SAME capture (id, expiry, instant). A concrete $asOf
        // (point-in-time chart) resolves that moment's context instead. Nothing is chosen here.
        $ctx = $this->context->resolve($symbol, null, $asOf);
        if ($ctx === null || $ctx->captureId === null) {
            return null;
        }

        $view = $this->migration->asOf($ctx->instrument, $ctx->captureId);

        return $view === null ? null : ChainLiquiditySnapshot::fromMigrationView($view);
    }
}
