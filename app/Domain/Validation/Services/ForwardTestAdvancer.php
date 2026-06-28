<?php

namespace App\Domain\Validation\Services;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\DTOs\EvaluationReport;
use App\Domain\Validation\DTOs\OpenPosition;
use App\Domain\Validation\DTOs\TradeEvent;
use App\Domain\Validation\Models\ForwardTest;
use App\Domain\Validation\Models\ForwardTestSnapshot;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Domain\Validation\Process\SequenceEvaluator;
use Carbon\CarbonImmutable;

/**
 * Advances a forward test by one daily snapshot (FT-1). Re-runs the frozen pipeline over the
 * post-deployment window (with pre-deploy bars loaded only to prime indicators), counts only
 * signals/trades dated on or after deployment, simulates capital with the frozen cost model,
 * compares against the in-sample baseline, and upserts the day's snapshot (idempotent).
 *
 * Re-run, not stateful: deterministic, and the append-only ledger preserves history.
 */
final class ForwardTestAdvancer
{
    private const MCX_FUTURES = ['CRUDEOIL', 'NATURALGAS'];

    public function __construct(
        private readonly DatasetGateway $gateway,
        private readonly StrategyEvaluator $evaluator,
        private readonly BacktestEngine $engine,
        private readonly CapitalSimulator $simulator,
        private readonly LabBacktestService $backtests,
        private readonly SequenceEvaluator $sequence,
        private readonly \App\Domain\Dataset\Services\CandleResampler $resampler,
    ) {}

    public function advance(ForwardTest $test, ?CarbonImmutable $asOf = null): ForwardTestSnapshot
    {
        $asOf ??= CarbonImmutable::now();
        $deployedAt = $test->deployedAt();
        $granularity = Granularity::tryFrom($test->granularity) ?? Granularity::M1;
        $costs = $this->costs($test);

        [$bars, $postDeployBars, $completed, $open] = $this->evaluateForward($test, $asOf, $deployedAt, $granularity);

        if (count($postDeployBars) === 0) {
            return $this->writeSnapshot($test, $asOf, 0, 0, 0, null, $test->starting_capital, $test->starting_capital, 0.0, 0.0, null);
        }

        $forwardReport = $this->reportFor($test, $completed, $open, count($postDeployBars), $deployedAt, $asOf, $granularity->value);
        $backtest = $this->engine->run($forwardReport, $bars);
        $simulation = $this->simulator->run($backtest, (float) $test->starting_capital, $costs);
        $summary = $this->backtests->summarize($backtest, $simulation);

        $signals = count($completed) + ($open ? 1 : 0);

        return $this->writeSnapshot(
            $test, $asOf,
            count($postDeployBars), $signals, count($completed),
            $this->openToArray($open),
            $simulation->grossFinalCapital, $simulation->netFinalCapital,
            $simulation->netReturnPct, $simulation->netMaxDrawdownPct,
            $this->deviation($test, $summary, count($completed), $deployedAt, $asOf),
            $summary->winRatePct, $summary->profitFactor,
        );
    }

    /**
     * Post-deploy completed trades + open position, recomputed read-only (no snapshot written) —
     * the Forward tab's trade list. Deterministic; the same evaluation a snapshot is built from.
     *
     * @return array{completed: TradeEvent[], open: ?OpenPosition}
     */
    public function forwardTrades(ForwardTest $test, ?CarbonImmutable $asOf = null): array
    {
        $asOf ??= CarbonImmutable::now();
        $deployedAt = $test->deployedAt();
        $granularity = Granularity::tryFrom($test->granularity) ?? Granularity::M1;
        [, , $completed, $open] = $this->evaluateForward($test, $asOf, $deployedAt, $granularity);

        return ['completed' => $completed, 'open' => $open];
    }

    /**
     * Read candles over [warmup … asOf] and evaluate the frozen strategy, returning only
     * post-deployment activity. A Process (Strategy-Builder) strategy runs the state-machine
     * evaluator — the same path the backtest uses — so forward matches in-sample.
     *
     * @return array{0: array, 1: array, 2: TradeEvent[], 3: ?OpenPosition}
     */
    private function evaluateForward(ForwardTest $test, CarbonImmutable $asOf, CarbonImmutable $deployedAt, Granularity $granularity): array
    {
        $bars = $this->candlePoints($test, $this->warmupStart($deployedAt, $granularity, $test->warmup_bars), $asOf, $granularity);
        $postDeployBars = array_filter($bars, fn ($b) => $b->ts->greaterThanOrEqualTo($deployedAt));
        if (count($postDeployBars) === 0) {
            return [$bars, $postDeployBars, [], null];
        }

        $evaluation = $test->process_snapshot
            ? $this->sequence->evaluate(StrategyProcess::fromArray($test->process_snapshot), $bars, $deployedAt, $asOf)
            : $this->evaluator->evaluate(
                $test->strategy->name ?? 'forward', $test->instrument, $test->ruleset_snapshot,
                $bars, $deployedAt, $asOf, $granularity->value,
            );

        /** @var TradeEvent[] $completed */
        $completed = array_values(array_filter($evaluation->trades, fn (TradeEvent $t) => $t->entryAt->greaterThanOrEqualTo($deployedAt)));

        return [$bars, $postDeployBars, $completed, $this->postDeployOpen($evaluation->openPosition, $deployedAt)];
    }

    /**
     * Candle bars for the window, with 1-minute as the single source of truth: an intraday
     * timeframe is resampled from the stored 1-min base (same as the backtest), so forward
     * matches in-sample on any timeframe. Daily/1-min read directly; falls back to a direct read
     * when no 1-min is stored.
     *
     * @return \App\Domain\Dataset\DTOs\Bar[]
     */
    private function candlePoints(ForwardTest $test, CarbonImmutable $from, CarbonImmutable $to, Granularity $granularity): array
    {
        $read = fn (Granularity $g) => $this->gateway->read(new DatasetQuery(
            kind: DatasetKind::Candle,
            instrument: $test->instrument,
            window: new TimeWindow($from, $to, $g),
            source: DataSource::SmartApiHistorical,
            contractExpiry: in_array($test->instrument, self::MCX_FUTURES, true) ? 'front' : '',
        ))->points;

        $minutes = $granularity->barLengthMinutes();
        if ($granularity === Granularity::M1 || $minutes === null) {
            return $read($granularity);
        }

        $base = $read(Granularity::M1);

        return $base !== [] ? $this->resampler->resample($base, $minutes) : $read($granularity);
    }

    private function postDeployOpen(?OpenPosition $open, CarbonImmutable $deployedAt): ?OpenPosition
    {
        return $open !== null && $open->entryAt->greaterThanOrEqualTo($deployedAt) ? $open : null;
    }

    /** @param TradeEvent[] $completed */
    private function reportFor(ForwardTest $test, array $completed, ?OpenPosition $open, int $barsEvaluated, CarbonImmutable $from, CarbonImmutable $to, string $g): EvaluationReport
    {
        $holdings = array_map(fn (TradeEvent $t) => $t->barsHeld, $completed);

        return new EvaluationReport(
            strategy: $test->strategy->name ?? 'forward',
            instrument: $test->instrument,
            from: $from, to: $to, granularity: $g,
            barsScanned: $barsEvaluated,
            entryCount: count($completed) + ($open ? 1 : 0),
            exitCount: count($completed),
            avgHoldingBars: $holdings === [] ? 0.0 : round(array_sum($holdings) / count($holdings), 1),
            minHoldingBars: $holdings === [] ? 0 : min($holdings),
            maxHoldingBars: $holdings === [] ? 0 : max($holdings),
            trades: $completed,
            openPosition: $open,
        );
    }

    private function deviation(ForwardTest $test, $summary, int $n, CarbonImmutable $deployedAt, CarbonImmutable $asOf): ?array
    {
        if (($test->baseline['available'] ?? false) !== true) {
            return null;
        }
        $days = max(1, (int) $deployedAt->diffInDays($asOf));

        return [
            'n' => $n,
            'live' => [
                'winRatePct' => $summary->winRatePct,
                'netReturnPct' => $summary->netReturnPct,
                'tradesPerDay' => round($n / $days, 2),
            ],
            'expected' => [
                'winRatePct' => $test->baseline['winRatePct'] ?? null,
                'netReturnPct' => $test->baseline['netReturnPct'] ?? null,
                'tradesPerDay' => $test->baseline['tradesPerDay'] ?? null,
            ],
        ];
    }

    private function writeSnapshot(ForwardTest $test, CarbonImmutable $asOf, int $bars, int $signals, int $trades, ?array $open, float $gross, float $net, float $netRet, float $maxDd, ?array $deviation, ?float $winRate = null, ?float $profitFactor = null): ForwardTestSnapshot
    {
        $snapshot = ForwardTestSnapshot::query()
            ->where('forward_test_id', $test->id)
            ->whereDate('as_of_date', $asOf->toDateString())
            ->first()
            ?? new ForwardTestSnapshot(['forward_test_id' => $test->id, 'as_of_date' => $asOf->toDateString()]);

        $snapshot->fill([
            'bars_evaluated' => $bars,
            'signals_to_date' => $signals,
            'trades_completed' => $trades,
            'win_rate_pct' => $winRate,
            'profit_factor' => $profitFactor,
            'open_position' => $open,
            'gross_capital' => $gross,
            'net_capital' => $net,
            'net_return_pct' => $netRet,
            'net_max_drawdown_pct' => $maxDd,
            'deviation' => $deviation,
        ])->save();

        $test->forceFill(['last_evaluated_at' => $asOf])->save();

        return $snapshot;
    }

    private function openToArray(?OpenPosition $open): ?array
    {
        return $open === null ? null : [
            'direction' => $open->direction->value,
            'entryAt' => $open->entryAt->toDateTimeString(),
            'entryPrice' => $open->entryPrice,
            'barsHeld' => $open->barsHeld,
        ];
    }

    private function costs(ForwardTest $test): CostModel
    {
        $c = $test->cost_model;

        return new CostModel(
            brokeragePerOrder: (float) ($c['brokeragePerOrder'] ?? 20),
            exchangeFeeBps: (float) ($c['exchangeFeeBps'] ?? 0.5),
            sttBps: (float) ($c['sttBps'] ?? 1.25),
            slippageBps: (float) ($c['slippageBps'] ?? 1.0),
        );
    }

    /** Pull back enough calendar days that the warmup bars are present before deployment. */
    private function warmupStart(CarbonImmutable $deployedAt, Granularity $g, int $warmupBars): CarbonImmutable
    {
        if ($warmupBars <= 0) {
            return $deployedAt;
        }
        $barsPerDay = match ($g) {
            Granularity::D1 => 1,
            Granularity::H1 => 6,
            Granularity::M15 => 25,
            Granularity::M5 => 75,
            default => 375,
        };
        $tradingDays = (int) ceil($warmupBars / max($barsPerDay, 1));

        return $deployedAt->subDays((int) ceil($tradingDays * 1.6) + 5);
    }
}
