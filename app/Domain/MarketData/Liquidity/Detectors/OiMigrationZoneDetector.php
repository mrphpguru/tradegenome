<?php

namespace App\Domain\MarketData\Liquidity\Detectors;

use App\Domain\MarketData\Liquidity\DTOs\LiquidityCandidate;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;

/**
 * LE-1A Step 4 · OI Migration Zone → LiquidityZone candidate. The zone price is the
 * destination strike (where the wall moved TO). Metadata preserves the origin strike,
 * destination strike, and migration direction as RAW facts only — `migrationDirection`
 * is pure strike geometry (destination vs origin), NOT an interpretation of what the
 * migration means and NOT a score. Later steps interpret/score; this only records.
 */
final class OiMigrationZoneDetector extends AbstractOiLiquidityDetector
{
    public function source(): LiquiditySourceType
    {
        return LiquiditySourceType::OiMigrationZone;
    }

    /**
     * @return array<string, mixed>
     */
    protected function metadataFor(LiquidityCandidate $candidate): array
    {
        $from = (float) ($candidate->metadata['from'] ?? 0.0);
        $to = (float) ($candidate->metadata['to'] ?? 0.0);

        return [
            'side' => $candidate->metadata['side'] ?? null,
            'originStrike' => $from,
            'destinationStrike' => $to,
            'shift' => (float) ($candidate->metadata['shift'] ?? 0.0),
            'migrationDirection' => match (true) {
                $to > $from => 'up',
                $to < $from => 'down',
                default => 'flat',
            },
        ];
    }
}
