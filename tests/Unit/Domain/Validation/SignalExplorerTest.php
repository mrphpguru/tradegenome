<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\Indicators\IndicatorEngine;
use App\Domain\Validation\Services\SignalExplorer;
use App\Domain\Validation\Strategy\ConditionEvaluator;
use App\Domain\Validation\Strategy\RulesetParser;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class SignalExplorerTest extends TestCase
{
    private function explorer(): SignalExplorer
    {
        return new SignalExplorer(new RulesetParser, new IndicatorEngine, new ConditionEvaluator);
    }

    private function closeBars(array $closes): array
    {
        $ts = CarbonImmutable::parse('2026-06-10 09:15:00');

        return array_map(function ($c) use (&$ts) {
            $bar = new Bar($ts, $c, $c, $c, $c, 1.0);
            $ts = $ts->addMinute();

            return $bar;
        }, $closes);
    }

    public function test_counts_entry_edges_not_every_true_bar(): void
    {
        $bars = $this->closeBars([99, 101, 102, 98, 103]); // crosses 100 up at idx1 and idx4
        $ruleset = ['entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]]];

        $report = $this->explorer()->explore(
            'Above 100', 'NIFTY', $ruleset, $bars,
            $bars[0]->ts, $bars[4]->ts, 'm1',
        );

        $this->assertSame(2, $report->signalCount);                 // edges, not the 3 true bars
        $this->assertSame(5, $report->barsScanned);
        $this->assertEquals($bars[1]->ts, $report->firstSignal);
        $this->assertEquals($bars[4]->ts, $report->lastSignal);
    }

    public function test_indicator_warmup_is_respected(): void
    {
        $bars = $this->closeBars(range(10, 29)); // ema3 is used after the library warm-up (5 × 3 candles): idx14
        $ruleset = [
            'indicators' => ['ema3' => ['fn' => 'ema', 'input' => 'close', 'period' => 3]],
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema3']]],
        ];

        $report = $this->explorer()->explore(
            'Close>EMA3', 'NIFTY', $ruleset, $bars,
            $bars[0]->ts, $bars[19]->ts, 'm1',
        );

        $this->assertGreaterThanOrEqual(1, $report->signalCount);
        $this->assertEquals($bars[14]->ts, $report->firstSignal); // first possible bar after warmup
    }

    public function test_multi_condition_all_must_hold(): void
    {
        // close must exceed BOTH a literal floor and ema2.
        $bars = $this->closeBars([100, 100, 100, 100, 100, 100, 100, 100, 100, 101, 105, 104, 110]); // ema2 used from idx9
        $ruleset = [
            'indicators' => ['ema2' => ['fn' => 'ema', 'input' => 'close', 'period' => 2]],
            'entry' => ['all' => [
                ['left' => 'close', 'op' => 'gt', 'right' => 'ema2'],
                ['left' => 'close', 'op' => 'gt', 'right' => 103],
            ]],
        ];

        $report = $this->explorer()->explore('Both', 'NIFTY', $ruleset, $bars, $bars[0]->ts, $bars[12]->ts, 'm1');

        // First bar clearing both 103 and ema2 is idx10 (105).
        $this->assertEquals($bars[10]->ts, $report->firstSignal);
    }
}
