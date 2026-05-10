<?php

namespace App\Domain\Execution\Support;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;

/**
 * Read-time aggregation of group state from its child executions.
 * Pure functions; no DB; no side effects.
 */
final class ExecutionGroupMetrics
{
    private const SCALE = 8;

    /**
     * Sum realized_pnl across closed children. Returns '0' for empty / no closed children.
     */
    public static function aggregateRealizedPnl(iterable $children): string
    {
        $total = '0';
        foreach ($children as $child) {
            if ($child->status !== ExecutionStatus::Closed || $child->realized_pnl === null) {
                continue;
            }
            $total = bcadd($total, (string) $child->realized_pnl, self::SCALE);
        }

        return $total;
    }

    /**
     * Derived group state from child statuses.
     *   all planned                           → 'planned'
     *   any open                              → 'in_progress'
     *   all terminal & at least one closed    → 'closed'
     *   all cancelled (none ever opened)      → 'cancelled'
     *   all abandoned (no closed, no planned) → 'abandoned'
     *   empty group                           → 'planned'
     */
    public static function derivedStatus(iterable $children): string
    {
        $counts = [
            'planned' => 0, 'open' => 0, 'closed' => 0,
            'cancelled' => 0, 'abandoned' => 0, 'total' => 0,
        ];

        foreach ($children as $child) {
            $counts['total']++;
            $counts[$child->status->value]++;
        }

        if ($counts['total'] === 0)        return 'planned';
        if ($counts['open'] > 0)           return 'in_progress';
        if ($counts['planned'] > 0)        return 'planned';
        if ($counts['closed'] > 0)         return 'closed';
        if ($counts['cancelled'] === $counts['total']) return 'cancelled';
        if ($counts['abandoned'] > 0)      return 'abandoned';

        return 'closed';
    }

    /**
     * Net direction across children.
     *   all long  → 'long'
     *   all short → 'short'
     *   mixed     → 'mixed'
     *   empty     → null
     */
    public static function netDirection(iterable $children): ?string
    {
        $longs  = 0;
        $shorts = 0;
        foreach ($children as $child) {
            $child->direction === Direction::Long ? $longs++ : $shorts++;
        }
        if ($longs + $shorts === 0) return null;
        if ($longs  > 0 && $shorts === 0) return 'long';
        if ($shorts > 0 && $longs  === 0) return 'short';

        return 'mixed';
    }

    public static function winnerCount(iterable $children): int
    {
        $count = 0;
        foreach ($children as $child) {
            if ($child->status === ExecutionStatus::Closed
                && $child->realized_pnl !== null
                && bccomp((string) $child->realized_pnl, '0', self::SCALE) > 0) {
                $count++;
            }
        }

        return $count;
    }
}
