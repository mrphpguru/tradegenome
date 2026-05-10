<?php

namespace App\Domain\Execution\Support;

use App\Domain\Execution\Enums\LegSide;

/**
 * Decimal-safe P&L calculator for multi-leg executions.
 *
 * Inputs and outputs are decimal-as-string. No floats anywhere — bcmath
 * everywhere — to preserve fidelity through aggregation.
 *
 * Realized P&L from legs uses signed cashflow:
 *   Buy  leg → cash out (−)
 *   Sell leg → cash in  (+)
 *   Realized = Σ sells − Σ buys − Σ fees
 *
 * Symmetric for long and short executions.
 */
final class PnlCalculator
{
    public const SCALE = 8;

    /**
     * Sum cashflows across an iterable of legs (or leg-shaped objects/arrays
     * exposing ->side, ->price, ->quantity, ->fees).
     */
    public static function realizedFromLegs(iterable $legs): string
    {
        $sellTotal = '0';
        $buyTotal  = '0';
        $feeTotal  = '0';

        foreach ($legs as $leg) {
            $cashflow = bcmul((string) $leg->price, (string) $leg->quantity, self::SCALE);

            if ($leg->side === LegSide::Sell) {
                $sellTotal = bcadd($sellTotal, $cashflow, self::SCALE);
            } else {
                $buyTotal = bcadd($buyTotal, $cashflow, self::SCALE);
            }

            if ($leg->fees !== null) {
                $feeTotal = bcadd($feeTotal, (string) $leg->fees, self::SCALE);
            }
        }

        return bcsub(bcsub($sellTotal, $buyTotal, self::SCALE), $feeTotal, self::SCALE);
    }

    /**
     * R-multiple = realized P&L / planned total risk.
     *   planned_total_risk = |planned_entry − planned_stop| × planned_quantity
     *
     * Returns null when planned values are missing or risk is zero
     * (no apples-to-apples reference for the trade).
     */
    public static function rMultiple(
        ?string $plannedQuantity,
        ?string $plannedEntry,
        ?string $plannedStop,
        string $realizedPnl,
    ): ?string {
        if ($plannedQuantity === null || $plannedEntry === null || $plannedStop === null) {
            return null;
        }

        $perUnitRisk = bcsub($plannedEntry, $plannedStop, self::SCALE);
        if (bccomp($perUnitRisk, '0', self::SCALE) < 0) {
            $perUnitRisk = bcmul($perUnitRisk, '-1', self::SCALE);
        }

        $totalRisk = bcmul($perUnitRisk, $plannedQuantity, self::SCALE);
        if (bccomp($totalRisk, '0', self::SCALE) <= 0) {
            return null;
        }

        return bcdiv($realizedPnl, $totalRisk, 2);
    }

    public static function isWin(string $pnl): bool
    {
        return bccomp($pnl, '0', self::SCALE) > 0;
    }

    public static function isLoss(string $pnl): bool
    {
        return bccomp($pnl, '0', self::SCALE) < 0;
    }
}
