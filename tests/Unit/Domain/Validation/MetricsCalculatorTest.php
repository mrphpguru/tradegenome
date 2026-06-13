<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Validation\Enums\ConfidenceTier;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\MetricBasis;
use App\Domain\Validation\Enums\Outcome;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Services\MetricsCalculator;
use App\Domain\Validation\ValueObjects\TradeResult;
use Tests\TestCase;

class MetricsCalculatorTest extends TestCase
{
    private function tr(Outcome $outcome, ?float $pct): TradeResult
    {
        return new TradeResult(Direction::Bull, $outcome, Regime::TrendingUp, pct: $pct, holdingBars: 5);
    }

    public function test_computes_the_headline_metrics_in_percent_basis(): void
    {
        $metrics = (new MetricsCalculator)->calculate([
            $this->tr(Outcome::Correct, 2.0),
            $this->tr(Outcome::Correct, 1.0),
            $this->tr(Outcome::Incorrect, -1.0),
            $this->tr(Outcome::Correct, 3.0),
            $this->tr(Outcome::Incorrect, -2.0),
            $this->tr(Outcome::Flat, 0.0),     // resolved but not scored
            $this->tr(Outcome::Pending, null),  // excluded entirely
        ], MetricBasis::Percent);

        $this->assertSame(6, $metrics->trades);          // non-pending (5 scored + 1 flat)
        $this->assertSame(5, $metrics->sample);          // scored only
        $this->assertSame(60.0, $metrics->winRate);      // 3/5
        $this->assertSame(0.6, $metrics->expectancy);    // (2+1-1+3-2)/5
        $this->assertSame(2.0, $metrics->profitFactor);  // 6 / 3
        $this->assertSame(2.0, $metrics->avgWin);
        $this->assertSame(-1.5, $metrics->avgLoss);
        $this->assertSame(-2.0, $metrics->maxDrawdown);  // worst dip of the equity curve
        $this->assertSame(ConfidenceTier::Low, $metrics->confidence); // n=5
        $this->assertSame(MetricBasis::Percent, $metrics->basis);
    }

    public function test_profit_factor_never_divides_by_zero(): void
    {
        $metrics = (new MetricsCalculator)->calculate([
            $this->tr(Outcome::Correct, 2.0),
            $this->tr(Outcome::Correct, 1.0),
        ], MetricBasis::Percent);

        $this->assertNull($metrics->profitFactor); // no losses → undefined, not a crash
        $this->assertNull($metrics->avgLoss);
        $this->assertSame(100.0, $metrics->winRate);
    }

    public function test_empty_or_all_pending_is_zero_sample(): void
    {
        $metrics = (new MetricsCalculator)->calculate([$this->tr(Outcome::Pending, null)], MetricBasis::Percent);

        $this->assertSame(0, $metrics->sample);
        $this->assertNull($metrics->winRate);
        $this->assertSame(ConfidenceTier::Low, $metrics->confidence);
    }

    public function test_confidence_tier_thresholds(): void
    {
        $calc = new MetricsCalculator;
        $this->assertSame(ConfidenceTier::Low, $calc->tier(29));
        $this->assertSame(ConfidenceTier::Medium, $calc->tier(30));
        $this->assertSame(ConfidenceTier::High, $calc->tier(100));
    }

    public function test_r_basis_uses_r_multiple_field(): void
    {
        $r = fn (Outcome $o, float $rm) => new TradeResult(Direction::Bull, $o, Regime::TrendingUp, rMultiple: $rm, pct: 99.0);

        $metrics = (new MetricsCalculator)->calculate([
            $r(Outcome::Correct, 2.0), $r(Outcome::Incorrect, -1.0),
        ], MetricBasis::RMultiple);

        $this->assertSame(2.0, $metrics->profitFactor); // 2R / 1R, from rMultiple not pct
        $this->assertSame(0.5, $metrics->expectancy);   // (2-1)/2
    }
}
