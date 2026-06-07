<?php

namespace App\Domain\BrokerFeed\Providers\KotakNeo;

use App\Domain\BrokerImport\DTOs\NormalizedRow;
use Carbon\CarbonImmutable;

/**
 * Maps the sidecar's clean position rows onto the IMP-1 `NormalizedRow`, so
 * Kotak feed data flows into the exact same composition + dedup + materialization
 * path as a CSV. Only closed round-trips (`net_qty == 0`) are emitted, mirroring
 * the IMP-1 "CLOSE" filter.
 */
final class KotakNeoPositionNormalizer
{
    /**
     * @param  array<int, array<string, mixed>>  $positions
     * @return array<int, NormalizedRow>
     */
    public function normalize(array $positions, CarbonImmutable $referenceDate): array
    {
        $rows = [];

        foreach ($positions as $position) {
            if ((int) ($position['net_qty'] ?? 0) !== 0) {
                continue; // still open — not a completed round-trip
            }

            $buyQty = (int) ($position['buy_qty'] ?? 0);
            $sellQty = (int) ($position['sell_qty'] ?? 0);
            if ($buyQty === 0 && $sellQty === 0) {
                continue;
            }

            $expiry = ! empty($position['expiry'])
                ? CarbonImmutable::parse((string) $position['expiry'], 'Asia/Kolkata')
                : null;

            $rows[] = new NormalizedRow(
                symbolRaw: (string) ($position['symbol'] ?? ''),
                underlying: isset($position['underlying']) ? (string) $position['underlying'] : null,
                strike: isset($position['strike']) ? (int) $position['strike'] : null,
                optType: isset($position['opt_type']) ? (string) $position['opt_type'] : null,
                expiry: $expiry,
                exchange: isset($position['exchange']) ? (string) $position['exchange'] : null,
                product: (string) ($position['product'] ?? ''),
                buyQty: $buyQty,
                buyAvgPrice: (string) ($position['buy_avg'] ?? '0'),
                sellQty: $sellQty,
                sellAvgPrice: (string) ($position['sell_avg'] ?? '0'),
                realizedPnl: (string) ($position['realized_pnl'] ?? '0'),
                status: 'CLOSE',
                unparseable: false,
            );
        }

        return $rows;
    }
}
