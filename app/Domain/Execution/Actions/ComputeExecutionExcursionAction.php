<?php

namespace App\Domain\Execution\Actions;

use App\Domain\Execution\DTOs\MfeMaeResult;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Metrics\MfeMaeAnalyzer;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\Enums\Timeframe;
use Carbon\CarbonImmutable;

/**
 * Enriches a closed execution leg with MFE/MAE from market-data candles over its
 * trade window, and persists the result. Deliberately OUTSIDE the deterministic
 * replay path (ExecutionLifecycleOrchestrator) — it depends on an external candle
 * fetch that may be unavailable, so it must never block a close or replay.
 *
 * Idempotent: historical candles for a fixed past window don't change, so a recompute
 * overwrites with the same values. excursion_computed_at is stamped only on success,
 * leaving data-unavailable executions naturally retryable. Touches only the excursion
 * columns — never realized_pnl / realized_r.
 */
final class ComputeExecutionExcursionAction
{
    public function __construct(
        private readonly MarketDataProvider $marketData,
        private readonly MfeMaeAnalyzer $analyzer,
    ) {}

    public function execute(StrategyExecution $execution): ?MfeMaeResult
    {
        if (! $this->isEligible($execution)) {
            return null;
        }

        $from = CarbonImmutable::parse($execution->opened_at);
        $to = CarbonImmutable::parse($execution->closed_at);
        $timeframe = Timeframe::forWindow(max(1, (int) $from->diffInMinutes($to)));

        $candles = $this->marketData->getCandles(
            new MarketInstrument($execution->symbol, $execution->market),
            $from,
            $to,
            $timeframe,
        );

        $result = $this->analyzer->analyze($execution, $candles);
        if ($result === null) {
            return null; // no data / no entry fills — leave null, retry later
        }

        $execution->forceFill([
            'mfe_points'            => $result->mfePoints,
            'mae_points'            => $result->maePoints,
            'mfe_percent'           => $result->mfePercent,
            'mae_percent'           => $result->maePercent,
            'mfe_r'                 => $result->mfeR,
            'mae_r'                 => $result->maeR,
            'excursion_computed_at' => now(),
        ])->save();

        return $result;
    }

    private function isEligible(StrategyExecution $execution): bool
    {
        return $execution->status === ExecutionStatus::Closed
            && $execution->opened_at !== null
            && $execution->closed_at !== null
            && $execution->symbol !== null
            && $execution->market !== null;
    }
}
