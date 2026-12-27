<?php

namespace App\Domain\StrategyCompiler\Blocks;

/**
 * How long a trade may stay open (owner 28 Dec 2026: "A trade can run intraday, some day, weekly, monthly … true in all market").
 * The rule keeps minutes (block time_in_trade); people read and choose hours, days, weeks or months. Counted from the entry on the
 * calendar, weekends included. Sentinel strategies/ir_eval.py (CAP_DAYS, long_trade) is the same rule.
 */
final class OpenFor
{
    /** A rule with no exit on the clock closes this long after its start. */
    public const CAP_DAYS = 3;

    public const MAX = 259_200;  // 180 days, as contracts/strategy_vocabulary.json

    public const UNITS = ['month' => 43_200, 'week' => 10_080, 'day' => 1_440, 'hour' => 60, 'minute' => 1];

    /** @return array{0: int, 1: string} 14400 → [10, 'day']; 90 → [90, 'minute'] */
    public static function split(int $minutes): array
    {
        foreach (self::UNITS as $unit => $size) {
            if ($minutes >= $size && $minutes % $size === 0) {
                return [intdiv($minutes, $size), $unit];
            }
        }

        return [$minutes, 'minute'];
    }

    public static function words(int $minutes): string
    {
        [$n, $unit] = self::split($minutes);

        return $n.' '.$unit.($n === 1 ? '' : 's');
    }

    public static function minutes(int $n, string $unit): int
    {
        return max(1, min(self::MAX, $n * (self::UNITS[$unit] ?? 1)));
    }

    public static function limit(array $ir): ?int
    {
        $all = array_map(fn ($b) => (int) ($b['params']['minutes'] ?? 0), array_filter($ir['exit'] ?? [], fn ($b) => ($b['block'] ?? null) === 'time_in_trade'));

        return $all === [] ? null : min($all);
    }

    /** A trade that may stay open past CAP_DAYS: one at a time, the next can start once it has closed. */
    public static function long(array $ir): bool
    {
        return OptionCatalog::held($ir) || (self::limit($ir) ?? 0) > self::CAP_DAYS * 1440 && ! self::closesByClock($ir);
    }

    /** Nothing in the rule says when an unfinished trade ends, so it ends after CAP_DAYS. */
    public static function capped(array $ir): bool
    {
        return ! self::closesByClock($ir) && self::limit($ir) === null && ! OptionCatalog::held($ir);
    }

    public static function closesByClock(array $ir): bool
    {
        return in_array('time_exit', array_column($ir['exit'] ?? [], 'block'), true);
    }
}
