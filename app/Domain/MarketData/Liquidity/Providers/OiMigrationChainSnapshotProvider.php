<?php

namespace App\Domain\MarketData\Liquidity\Providers;

use App\Domain\MarketData\Context\MarketContextResolver;
use App\Domain\MarketData\Liquidity\Contracts\ChainSnapshotProvider;
use App\Domain\MarketData\Liquidity\DTOs\ChainLiquiditySnapshot;
use App\Domain\MarketData\Models\OptionChainCapture;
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
    /** Captures are stored under this source (mirrors OptionChainMigration). */
    private const SOURCE = 'kotak';

    public function __construct(
        private readonly OptionChainMigration $migration,
        private readonly MarketContextResolver $context,
    ) {}

    public function forInstrument(string $symbol, CarbonImmutable $asOf): ?ChainLiquiditySnapshot
    {
        // Same expiry the rest of the page reads (front by default). Without this the card picked
        // whichever expiry was captured most recently before $asOf — a different contract from the
        // cockpit and Option Structure cards. Expiry comes only from MarketContextResolver.
        $ctx = $this->context->resolve($symbol, null, $asOf);
        if ($ctx === null) {
            return null;
        }

        $capture = OptionChainCapture::query()
            ->where('underlying', $ctx->instrument)->where('source', self::SOURCE)
            ->whereDate('expiry_date', $ctx->expiry)
            ->where('captured_at', '<=', $asOf)
            ->latest('captured_at')
            ->first()
            ?? OptionChainCapture::query()
                ->where('underlying', $ctx->instrument)->where('source', self::SOURCE)
                ->whereDate('expiry_date', $ctx->expiry)
                ->oldest('captured_at')
                ->first();

        if ($capture === null) {
            return null;
        }

        $view = $this->migration->asOf($ctx->instrument, $capture->id);

        return $view === null ? null : ChainLiquiditySnapshot::fromMigrationView($view);
    }
}
