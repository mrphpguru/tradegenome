<?php

namespace Tests\Unit\Domain\Analytics;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Metrics\CohortAnalyzer;
use App\Domain\Analytics\Metrics\Expectancy;
use App\Domain\Analytics\Metrics\TradeCount;
use App\Domain\Analytics\Metrics\WinRate;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\TestCase;

class CohortAnalyzerTest extends TestCase
{
    public function test_splits_collection_by_predicate_and_computes_metrics_on_each_side(): void
    {
        // 4 trades on NIFTY (winners), 2 on BANKNIFTY (losers)
        $executions = collect([
            $this->exec('NIFTY',     '100'),
            $this->exec('NIFTY',     '50'),
            $this->exec('NIFTY',     '75'),
            $this->exec('NIFTY',     '25'),
            $this->exec('BANKNIFTY', '-40'),
            $this->exec('BANKNIFTY', '-60'),
        ]);

        $report = (new CohortAnalyzer)->analyze(
            closedExecutions: $executions,
            predicate:        fn (StrategyExecution $e) => $e->symbol === 'NIFTY',
            metrics:          [new TradeCount, new WinRate, new Expectancy],
            name:             'symbol_split',
            matchingLabel:    'NIFTY',
            complementLabel:  'BANKNIFTY',
            period:           $this->dummyPeriod(),
            scope:            new Scope(userId: 1),
        );

        $this->assertSame('NIFTY',     $report->matching->label);
        $this->assertSame('BANKNIFTY', $report->complement->label);

        $this->assertSame(4, $report->matching->sampleSize);
        $this->assertSame(2, $report->complement->sampleSize);

        $this->assertSame('1.0000', $report->matching->metric(MetricKey::WinRate)->value);   // 4/4
        $this->assertSame('0.0000', $report->complement->metric(MetricKey::WinRate)->value); // 0/2
        $this->assertSame('62.50',  $report->matching->metric(MetricKey::Expectancy)->value);
        $this->assertSame('-50.00', $report->complement->metric(MetricKey::Expectancy)->value);

        // Delta sample size = min of two cohorts
        $this->assertSame(2, $report->delta[MetricKey::TradeCount->value]->sampleSize);
        // Delta is computed at scale=4 in CohortAnalyzer to preserve precision
        // for the highest-precision metric (WinRate). Individual cohort values
        // remain at their native scale (Expectancy = 2 dp).
        $this->assertSame('112.5000', $report->delta[MetricKey::Expectancy->value]->value);
    }

    public function test_delta_is_zero_when_a_cohort_is_empty(): void
    {
        $executions = collect([
            $this->exec('NIFTY', '100'),
            $this->exec('NIFTY', '50'),
        ]);

        $report = (new CohortAnalyzer)->analyze(
            closedExecutions: $executions,
            predicate:        fn (StrategyExecution $e) => $e->symbol === 'CRUDE', // matches none
            metrics:          [new Expectancy],
            name:             'empty_cohort',
            matchingLabel:    'has crude',
            complementLabel:  'no crude',
            period:           $this->dummyPeriod(),
            scope:            new Scope(userId: 1),
        );

        $this->assertSame(0, $report->matching->sampleSize);
        $this->assertSame(2, $report->complement->sampleSize);

        // Delta should be zero with sampleSize 0 (since matching side has no samples)
        $this->assertSame(0, $report->delta[MetricKey::Expectancy->value]->sampleSize);
        $this->assertSame('0', $report->delta[MetricKey::Expectancy->value]->value);
    }

    public function test_data_as_of_reflects_max_updated_at(): void
    {
        $a = $this->exec('NIFTY', '100');
        $a->updated_at = CarbonImmutable::parse('2026-05-10 10:00:00');
        $b = $this->exec('NIFTY', '50');
        $b->updated_at = CarbonImmutable::parse('2026-05-11 15:00:00'); // newer

        $report = (new CohortAnalyzer)->analyze(
            closedExecutions: collect([$a, $b]),
            predicate:        fn () => true,
            metrics:          [new TradeCount],
            name:             'all',
            matchingLabel:    'all',
            complementLabel:  'none',
            period:           $this->dummyPeriod(),
            scope:            new Scope(userId: 1),
        );

        $this->assertSame('2026-05-11 15:00:00', $report->dataAsOf->format('Y-m-d H:i:s'));
    }

    private function exec(string $symbol, ?string $pnl): StrategyExecution
    {
        return new StrategyExecution([
            'user_id'             => 1,
            'strategy_version_id' => 1,
            'symbol'              => $symbol,
            'market'              => 'nse',
            'direction'           => 'long',
            'status'              => 'closed',
            'planned_at'          => CarbonImmutable::parse('2026-05-10 09:00:00'),
            'opened_at'           => CarbonImmutable::parse('2026-05-10 09:15:00'),
            'closed_at'           => CarbonImmutable::parse('2026-05-10 15:00:00'),
            'realized_pnl'        => $pnl,
        ]);
    }

    private function dummyPeriod(): Period
    {
        return new Period(
            start:       CarbonImmutable::parse('2026-05-01 00:00:00', 'Asia/Kolkata'),
            end:         CarbonImmutable::parse('2026-06-01 00:00:00', 'Asia/Kolkata'),
            granularity: PeriodGranularity::Month,
            label:       'May 2026',
        );
    }
}
