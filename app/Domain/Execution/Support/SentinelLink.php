<?php

namespace App\Domain\Execution\Support;

use App\Domain\Execution\Models\StrategyExecution;

/**
 * "Analyze in Sentinel": the local Sentinel viewer URL that opens this trade (config/sentinel.php). Only executions
 * with verified UTC times are offered — the viewer draws fills at their instants, and a legacy row's basis is
 * unverified (timestamp audit). Null when no viewer serves the symbol.
 */
final class SentinelLink
{
    public static function key(string $symbol): string
    {
        $k = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $symbol) ?? '');

        return str_starts_with(strtoupper($symbol), 'B-') ? substr($k, 1) : $k;
    }

    public static function forExecution(StrategyExecution $execution): ?string
    {
        if ($execution->time_basis !== StrategyExecution::TIME_BASIS_UTC || $execution->opened_at === null) {
            return null;
        }
        $base = config('sentinel.viewers')[self::key((string) $execution->symbol)] ?? null;

        return $base === null ? null : rtrim($base, '/').'/?trade='.$execution->id;
    }
}
