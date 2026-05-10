<?php

namespace App\Domain\Execution\Support;

use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;

/**
 * Pure leg-aggregation math: net quantity, average entry, open quantity.
 * No domain knowledge of execution direction — direction-aware logic lives
 * in actions that call these helpers with the right leg subset.
 */
final class PositionMath
{
    public const SCALE = 8;

    /**
     * Signed net quantity:
     *   + = net long (buy total > sell total)
     *   − = net short
     *   0 = flat
     */
    public static function netQuantity(iterable $legs): string
    {
        $net = '0';
        foreach ($legs as $leg) {
            $net = $leg->side === LegSide::Buy
                ? bcadd($net, (string) $leg->quantity, self::SCALE)
                : bcsub($net, (string) $leg->quantity, self::SCALE);
        }

        return $net;
    }

    public static function isFlat(iterable $legs): bool
    {
        return bccomp(self::netQuantity($legs), '0', self::SCALE) === 0;
    }

    /**
     * Weighted-average price across opening legs (entry + scale_in).
     * Returns null when no opening legs exist (defensive).
     */
    public static function averageEntryPrice(iterable $legs): ?string
    {
        $totalCost = '0';
        $totalQty  = '0';

        foreach ($legs as $leg) {
            if (! in_array($leg->kind, [LegKind::Entry, LegKind::ScaleIn], true)) {
                continue;
            }
            $totalCost = bcadd(
                $totalCost,
                bcmul((string) $leg->price, (string) $leg->quantity, self::SCALE),
                self::SCALE,
            );
            $totalQty = bcadd($totalQty, (string) $leg->quantity, self::SCALE);
        }

        if (bccomp($totalQty, '0', self::SCALE) === 0) {
            return null;
        }

        return bcdiv($totalCost, $totalQty, self::SCALE);
    }

    /**
     * Open quantity (direction-agnostic):
     *   sum(opening leg quantities) − sum(closing leg quantities)
     *
     * For a single-leg trade with one entry of 10 and no closes → 10
     * For a scale-in: entry 10 + scale_in 5 − 0 closes → 15 open
     * For a partial exit: entry 10 + 0 scale_in − partial_exit 4 → 6 open
     */
    public static function openQuantity(iterable $legs): string
    {
        $opening = '0';
        $closing = '0';

        foreach ($legs as $leg) {
            $q = (string) $leg->quantity;
            if ($leg->kind->isOpening()) {
                $opening = bcadd($opening, $q, self::SCALE);
            } elseif ($leg->kind->isClosing()) {
                $closing = bcadd($closing, $q, self::SCALE);
            }
        }

        return bcsub($opening, $closing, self::SCALE);
    }
}
