<?php

namespace App\Domain\BrokerImport\Services;

use App\Domain\BrokerImport\DTOs\NormalizedRow;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;

/**
 * Row-level import dedup. Gives every importable position a deterministic
 * `dedup_key` so the same trade can't be imported twice — whether by
 * re-uploading the same file, a re-export, or (later) an automated re-sync.
 *
 * Identity is the instrument *on a trading day*, not its prices/quantities:
 * a corrected re-export with a different P&L is still the same position.
 *
 * Source-aware discriminator:
 *  - Positions CSV (no timestamps, aggregated per symbol per day) → trading date.
 *  - Contract note / trade book (timestamped fills) → the open/close times, so
 *    legitimate intraday re-entries of the same symbol stay distinct.
 */
final class ImportDedupChecker
{
    public static function key(
        string $symbolRaw,
        CarbonImmutable $tradingDate,
        ?CarbonImmutable $openedAt = null,
        ?CarbonImmutable $closedAt = null,
    ): string {
        $instrument = preg_replace('/\s+/', ' ', trim(mb_strtolower($symbolRaw)));

        $discriminator = ($openedAt !== null && $closedAt !== null)
            ? $openedAt->toIso8601String().'|'.$closedAt->toIso8601String()
            : $tradingDate->format('Y-m-d');

        return hash('sha256', $instrument.'|'.$discriminator);
    }

    public function keyForRow(NormalizedRow $row, CarbonImmutable $tradingDate): string
    {
        return self::key($row->symbolRaw, $tradingDate, $row->openedAt, $row->closedAt);
    }

    /**
     * Which of $keys already exist for this user (so the compose screen can
     * grey those rows out before any duplicate is ever created).
     *
     * @param  array<int, string>  $keys
     * @return array<int, string>
     */
    public function existingKeys(int $userId, array $keys): array
    {
        $keys = array_values(array_unique(array_filter($keys)));
        if ($keys === []) {
            return [];
        }

        return StrategyExecution::query()
            ->where('user_id', $userId)
            ->whereIn('dedup_key', $keys)
            ->pluck('dedup_key')
            ->all();
    }
}
