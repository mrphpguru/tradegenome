<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Indicators\IndicatorEngine;
use App\Domain\Validation\Services\BacktestEngine;
use App\Domain\Validation\Services\CandleRegimeClassifier;
use App\Domain\Validation\Services\StrategyEvaluator;
use App\Domain\Validation\Strategy\ConditionEvaluator;
use App\Domain\Validation\Strategy\RulesetParser;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class BacktestEngineTest extends TestCase
{
    private function evaluator(): StrategyEvaluator
    {
        return new StrategyEvaluator(new RulesetParser, new IndicatorEngine, new ConditionEvaluator);
    }

    /** @param array<int, array{0:float,1:float,2:float,3:float}> $rows [open, high, low, close] */
    private function bars(array $rows): array
    {
        $ts = CarbonImmutable::parse('2026-06-10 09:15:00');

        return array_map(function ($r) use (&$ts) {
            $bar = new Bar($ts, $r[0], $r[1], $r[2], $r[3], 1.0);
            $ts = $ts->addMinute();

            return $bar;
        }, $rows);
    }

    private function report(array $ruleset, array $bars)
    {
        $evaluation = $this->evaluator()->evaluate('S', 'NIFTY', $ruleset, $bars, $bars[0]->ts, end($bars)->ts, 'm1');

        return (new BacktestEngine)->run($evaluation, $bars);
    }

    public function test_long_return_mfe_mae_over_the_path(): void
    {
        $bars = $this->bars([
            [99, 99, 99, 99],
            [101, 101, 101, 101],   // enter @ 101
            [100, 108, 99, 105],    // held: high 108, low 99
            [100, 103, 95, 98],     // exit signal @ close 98
        ]);
        $ruleset = [
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]],
            'exit' => ['signal' => ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 100]]]],
        ];

        $report = $this->report($ruleset, $bars);

        $this->assertSame(1, $report->tradeCount);
        $o = $report->outcomes[0];
        $this->assertSame(-2.9703, $o->returnPct);   // (98-101)/101
        $this->assertSame(6.9307, $o->mfePct);       // best: high 108
        $this->assertSame(-5.9406, $o->maePct);      // worst: low 95
        $this->assertSame(2, $o->holdingBars);
    }

    public function test_short_inverts_return_and_excursions(): void
    {
        $bars = $this->bars([
            [101, 101, 101, 101],
            [99, 99, 99, 99],       // enter short @ 99
            [100, 105, 92, 101],    // exit signal @ close 101; high 105, low 92
        ]);
        $ruleset = [
            'direction' => 'bear',
            'entry' => ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 100]]],
            'exit' => ['signal' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]]],
        ];

        $o = $this->report($ruleset, $bars)->outcomes[0];

        $this->assertSame(-2.0202, $o->returnPct);   // short, price rose: -(101-99)/99
        $this->assertSame(7.0707, $o->mfePct);       // favorable = low 92
        $this->assertSame(-6.0606, $o->maePct);      // adverse = high 105
    }

    public function test_mae_captures_intrabar_excursion_beyond_exit(): void
    {
        $bars = $this->bars([
            [99, 99, 99, 99],
            [100, 100, 100, 100],   // enter @ 100
            [100, 101, 90, 100],    // time exit @ close 100, but low pierced 90
        ]);
        $ruleset = [
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 99]]],
            'exit' => ['time' => ['bars' => 1]],
        ];

        $o = $this->report($ruleset, $bars)->outcomes[0];

        $this->assertSame(0.0, $o->returnPct);   // exit == entry
        $this->assertSame(1.0, $o->mfePct);      // high 101
        $this->assertSame(-10.0, $o->maePct);    // low 90 — invisible to entry/exit prices alone
    }

    public function test_aggregates_over_multiple_trades(): void
    {
        $bars = $this->bars([
            [99, 99, 99, 99],
            [101, 101, 101, 101],   // enter @ 101
            [100, 102, 100, 98],    // exit @ 98  (ret -2.9703)
            [101, 101, 101, 101],   // re-enter @ 101
            [100, 106, 100, 99],    // exit @ 99  (ret -1.9802)
        ]);
        $ruleset = [
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]],
            'exit' => ['signal' => ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 100]]]],
        ];

        $report = $this->report($ruleset, $bars);

        $this->assertSame(2, $report->tradeCount);
        $this->assertSame(-2.9703, $report->minReturnPct);
        $this->assertSame(-1.9802, $report->maxReturnPct);
        $this->assertSame(1.0, $report->avgHoldingBars);
        $this->assertGreaterThan(0, $report->avgMfePct);
        $this->assertLessThan(0, $report->avgMaePct);
    }

    public function test_tags_entry_regime_when_classifier_present(): void
    {
        // Lead-in rises 100 → 101 by the entry bar (net +1% ≥ 0.5%) → TrendingUp at entry.
        $bars = $this->bars([
            [100, 100, 100, 100],
            [101, 101, 101, 101],   // enter @ 101; entry-window [100→101] is trending up
            [100, 102, 100, 98],    // exit @ 98
        ]);
        $ruleset = [
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]],
            'exit' => ['signal' => ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 100]]]],
        ];
        $evaluation = $this->evaluator()->evaluate('S', 'NIFTY', $ruleset, $bars, $bars[0]->ts, end($bars)->ts, 'm1');

        $report = (new BacktestEngine(new CandleRegimeClassifier))->run($evaluation, $bars);

        $this->assertSame(Regime::TrendingUp, $report->outcomes[0]->regime);
    }

    public function test_regime_unknown_without_a_classifier(): void
    {
        $bars = $this->bars([
            [100, 100, 100, 100],
            [101, 101, 101, 101],
            [100, 102, 100, 98],
        ]);
        $ruleset = [
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]],
            'exit' => ['signal' => ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 100]]]],
        ];

        $report = $this->report($ruleset, $bars); // helper uses `new BacktestEngine` (no classifier)

        $this->assertSame(Regime::Unknown, $report->outcomes[0]->regime);
    }

    public function test_empty_when_no_trades(): void
    {
        $bars = $this->bars([[99, 99, 99, 99], [98, 98, 98, 98]]);
        $ruleset = ['entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]]];

        $report = $this->report($ruleset, $bars);

        $this->assertSame(0, $report->tradeCount);
        $this->assertSame(0.0, $report->avgReturnPct);
        $this->assertSame([], $report->outcomes);
    }
}
