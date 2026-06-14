<?php

namespace App\Domain\Validation\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\DTOs\BacktestReport;
use App\Domain\Validation\DTOs\TradeOutcome;
use App\Domain\Validation\Enums\ExitKind;
use App\Domain\Validation\Position\PositionLeg;
use App\Domain\Validation\Position\PositionPlan;

/**
 * Splits each completed trade into lot legs per a PositionPlan (Validation context, P3-M1). This
 * is pure trade *accounting* layered on top of the evaluator's output — it never re-runs signal
 * generation or changes when a trade opens/closes. The evaluator still emits one entry and one
 * (runner) exit; this scans the bar path between them and, if the partial target was touched
 * intrabar before the runner exit, peels off the partial as its own leg.
 *
 * Fill convention for the partial = the exact target level on an intrabar touch — identical to
 * the evaluator's existing target-barrier convention, so no new fill semantics are introduced.
 */
final class PositionAccountant
{
    /**
     * Per-trade legs aligned by index with $report->outcomes.
     *
     * @param  Bar[]  $bars  the exact window the backtest ran on (ascending)
     * @return array<int, PositionLeg[]>
     */
    public function apply(BacktestReport $report, array $bars, PositionPlan $plan): array
    {
        $indexByTs = [];
        foreach ($bars as $i => $bar) {
            $indexByTs[$bar->ts->getTimestamp()] = $i;
        }

        return array_map(fn (TradeOutcome $o) => $this->legsFor($o, $bars, $indexByTs, $plan), $report->outcomes);
    }

    /**
     * @param  Bar[]  $bars
     * @param  array<int,int>  $indexByTs
     * @return PositionLeg[]
     */
    public function legsFor(TradeOutcome $trade, array $bars, array $indexByTs, PositionPlan $plan): array
    {
        $runnerLeg = fn (int $qty) => new PositionLeg(
            quantity: $qty,
            direction: $trade->direction,
            entryAt: $trade->entryAt,
            entryPrice: $trade->entryPrice,
            exitAt: $trade->exitAt,
            exitPrice: $trade->exitPrice,
            exitReason: $trade->exitReason,
        );

        if (! $plan->hasPartial()) {
            return [$runnerLeg($plan->entryQuantity)];
        }

        $touch = $this->partialTouch($trade, $bars, $indexByTs, $plan);
        if ($touch === null) {
            // Target never reached before the runner exit — the whole position exits as the runner.
            return [$runnerLeg($plan->entryQuantity)];
        }

        return [
            new PositionLeg(
                quantity: $plan->partial->quantity,
                direction: $trade->direction,
                entryAt: $trade->entryAt,
                entryPrice: $trade->entryPrice,
                exitAt: $touch['at'],
                exitPrice: $touch['price'],
                exitReason: ExitKind::Target,
            ),
            $runnerLeg($plan->runnerQuantity()),
        ];
    }

    /**
     * First bar after entry (through the exit bar) whose favourable extreme reaches the partial
     * target level. Returns the fill price (the target level) and that bar's timestamp, or null.
     *
     * @param  Bar[]  $bars
     * @param  array<int,int>  $indexByTs
     * @return array{at:\Carbon\CarbonImmutable,price:float}|null
     */
    private function partialTouch(TradeOutcome $trade, array $bars, array $indexByTs, PositionPlan $plan): ?array
    {
        $entryIdx = $indexByTs[$trade->entryAt->getTimestamp()] ?? null;
        $exitIdx = $indexByTs[$trade->exitAt->getTimestamp()] ?? null;
        if ($entryIdx === null || $exitIdx === null) {
            return null;
        }

        $sign = $trade->direction->sign();
        $target = $trade->entryPrice + $sign * $plan->partial->points;

        for ($i = $entryIdx + 1; $i <= $exitIdx; $i++) {
            $favExtreme = $sign > 0 ? $bars[$i]->high : $bars[$i]->low;
            if ($sign * ($favExtreme - $target) >= 0) {
                return ['at' => $bars[$i]->ts, 'price' => $target];
            }
        }

        return null;
    }
}
