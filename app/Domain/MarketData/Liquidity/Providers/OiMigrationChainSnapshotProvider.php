<?php

namespace App\Domain\MarketData\Liquidity\Providers;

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
    ) {}

    public function forInstrument(string $symbol, CarbonImmutable $asOf): ?ChainLiquiditySnapshot
    {
        $capture = OptionChainCapture::query()
            ->where('underlying', $symbol)->where('source', self::SOURCE)
            ->where('captured_at', '<=', $asOf)
            ->latest('captured_at')
            ->first()
            ?? OptionChainCapture::query()
                ->where('underlying', $symbol)->where('source', self::SOURCE)
                ->oldest('captured_at')
                ->first();

        if ($capture === null) {
            return null;
        }

        $view = $this->migration->asOf($symbol, $capture->id);

        return $view === null ? null : ChainLiquiditySnapshot::fromMigrationView($view);
    }
}
