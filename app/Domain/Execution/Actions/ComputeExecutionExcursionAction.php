<?php

namespace App\Domain\Execution\Actions;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Execution\DTOs\MfeMaeResult;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Metrics\MfeMaeAnalyzer;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\MarketData\Consumption\MarketDataRepository;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\Identity\Services\InstrumentRegistry;
use Carbon\CarbonImmutable;

/**
 * Enriches a closed execution leg with MFE/MAE from market-data candles over its trade
 * window, and persists the result. Deliberately OUTSIDE the deterministic replay path
 * (ExecutionLifecycleOrchestrator) — it depends on candle availability, so it must never
 * block a close or replay.
 *
 * Reads through the canonical {@see MarketDataRepository} (Consumer Convergence): it resolves
 * the execution's symbol to a canonical Instrument and reads stored warehouse candles — no
 * on-demand broker fetch. An un-onboarded symbol (a dated future / option with no canonical
 * series) yields no data → null, naturally retryable once that instrument is onboarded.
 *
 * Idempotent: historical candles for a fixed past window don't change, so a recompute
 * overwrites with the same values. excursion_computed_at is stamped only on success. Touches
 * only the excursion columns — never realized_pnl / realized_r.
 */
final class ComputeExecutionExcursionAction
{
    /** Beyond this many days, read daily bars instead of 1-minute (bounded reads; daily extremes suffice). */
    private const INTRADAY_MAX_DAYS = 5;

    public function __construct(
        private readonly MarketDataRepository $marketData,
        private readonly InstrumentRegistry $instruments,
        private readonly MfeMaeAnalyzer $analyzer,
    ) {}

    public function execute(StrategyExecution $execution): ?MfeMaeResult
    {
        if (! $this->isEligible($execution)) {
            return null;
        }

        $instrument = $this->instruments->primaryForUnderlying((string) $execution->symbol);
        if ($instrument === null) {
            return null; // symbol not onboarded as a canonical series — retry once it is
        }

        $from = CarbonImmutable::parse($execution->opened_at);
        $to = CarbonImmutable::parse($execution->closed_at);
        $granularity = $from->diffInDays($to) <= self::INTRADAY_MAX_DAYS ? Granularity::M1 : Granularity::D1;

        $series = $this->marketData->candles($instrument, new TimeWindow($from, $to, $granularity));

        $result = $this->analyzer->analyze($execution, $this->toCandles($series->points));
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

    /**
     * Adapt warehouse Bars (floats) to the analyzer's Candle DTOs (bcmath strings), pinning
     * to the store's 4-dp precision so the excursion math stays exact.
     *
     * @param  Bar[]  $bars
     * @return Candle[]
     */
    private function toCandles(array $bars): array
    {
        return array_map(fn (Bar $b) => new Candle(
            timestamp: $b->ts,
            open: sprintf('%.4f', $b->open),
            high: sprintf('%.4f', $b->high),
            low: sprintf('%.4f', $b->low),
            close: sprintf('%.4f', $b->close),
            volume: $b->volume !== null ? (string) (int) $b->volume : null,
        ), $bars);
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
