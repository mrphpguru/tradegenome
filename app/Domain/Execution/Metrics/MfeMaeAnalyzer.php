<?php

namespace App\Domain\Execution\Metrics;

use App\Domain\Execution\DTOs\MfeMaeResult;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Support\PnlCalculator;
use App\Domain\MarketData\DTOs\Candle;

/**
 * Pure MFE/MAE calculator for one execution leg. Given the leg's entry (weighted
 * average of its opening fills) and the candle high/low over the trade window:
 *
 *   Long  → MFE = highestHigh − entry,  MAE = lowestLow  − entry
 *   Short → MFE = entry − lowestLow,    MAE = entry − highestHigh
 *
 * MFE is favorable (≥0 within the move), MAE is adverse (≤0). R reuses
 * PnlCalculator::rMultiple by feeding the excursion P&L (points × entry qty), so
 * mfe_r / mae_r sit on the same planned-risk basis as realized_r. bcmath throughout
 * (truncate, never round). Returns null when there are no candles or no entry fills.
 */
final class MfeMaeAnalyzer
{
    private const SCALE = PnlCalculator::SCALE;

    /** @param array<int, Candle> $candles */
    public function analyze(StrategyExecution $execution, array $candles): ?MfeMaeResult
    {
        if ($candles === []) {
            return null;
        }

        [$entryPrice, $entryQty] = $this->entry($execution);
        if ($entryPrice === null) {
            return null;
        }

        [$highestHigh, $lowestLow] = $this->extremes($candles);

        if ($execution->direction === Direction::Short) {
            $mfePoints = bcsub($entryPrice, $lowestLow, self::SCALE);
            $maePoints = bcsub($entryPrice, $highestHigh, self::SCALE);
        } else {
            $mfePoints = bcsub($highestHigh, $entryPrice, self::SCALE);
            $maePoints = bcsub($lowestLow, $entryPrice, self::SCALE);
        }

        return new MfeMaeResult(
            mfePoints: $mfePoints,
            maePoints: $maePoints,
            mfePercent: $this->percent($mfePoints, $entryPrice),
            maePercent: $this->percent($maePoints, $entryPrice),
            mfeR: $this->rMultiple($execution, $mfePoints, $entryQty),
            maeR: $this->rMultiple($execution, $maePoints, $entryQty),
        );
    }

    /**
     * Weighted-average entry price + total quantity across opening fills
     * (Entry + ScaleIn). Returns [null, '0'] when the leg has no opening fills.
     *
     * @return array{0: ?string, 1: string}
     */
    private function entry(StrategyExecution $execution): array
    {
        $qty = '0';
        $notional = '0';

        foreach ($execution->legs as $leg) {
            if (! in_array($leg->kind, [LegKind::Entry, LegKind::ScaleIn], true)) {
                continue;
            }
            $legQty = (string) $leg->quantity;
            $qty = bcadd($qty, $legQty, self::SCALE);
            $notional = bcadd($notional, bcmul((string) $leg->price, $legQty, self::SCALE), self::SCALE);
        }

        if (bccomp($qty, '0', self::SCALE) <= 0) {
            return [null, '0'];
        }

        return [bcdiv($notional, $qty, self::SCALE), $qty];
    }

    /**
     * @param  array<int, Candle>  $candles
     * @return array{0: string, 1: string} [highestHigh, lowestLow]
     */
    private function extremes(array $candles): array
    {
        $highestHigh = $candles[0]->high;
        $lowestLow = $candles[0]->low;

        foreach ($candles as $candle) {
            if (bccomp($candle->high, $highestHigh, self::SCALE) > 0) {
                $highestHigh = $candle->high;
            }
            if (bccomp($candle->low, $lowestLow, self::SCALE) < 0) {
                $lowestLow = $candle->low;
            }
        }

        return [$highestHigh, $lowestLow];
    }

    private function percent(string $points, string $entryPrice): ?string
    {
        if (bccomp($entryPrice, '0', self::SCALE) === 0) {
            return null;
        }

        return bcmul(bcdiv($points, $entryPrice, self::SCALE), '100', 4);
    }

    private function rMultiple(StrategyExecution $execution, string $points, string $entryQty): ?string
    {
        $excursionPnl = bcmul($points, $entryQty, self::SCALE);

        return PnlCalculator::rMultiple(
            $execution->planned_quantity !== null ? (string) $execution->planned_quantity : null,
            $execution->planned_entry !== null ? (string) $execution->planned_entry : null,
            $execution->planned_stop !== null ? (string) $execution->planned_stop : null,
            $excursionPnl,
        );
    }
}
