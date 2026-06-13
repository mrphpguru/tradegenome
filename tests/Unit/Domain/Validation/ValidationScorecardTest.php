<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Validation\DTOs\CallOutcome;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\MetricBasis;
use App\Domain\Validation\Enums\Outcome;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Services\MetricsCalculator;
use App\Domain\Validation\Services\ValidationScorecard;
use App\Domain\Validation\ValueObjects\CallSpec;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class ValidationScorecardTest extends TestCase
{
    private int $day = 10;

    private function scorecard(): ValidationScorecard
    {
        return new ValidationScorecard(new MetricsCalculator);
    }

    private function outcome(Direction $dir, Regime $regime, Outcome $outcome, float $retClose, ?float $stop = null): CallOutcome
    {
        $call = new CallSpec('NIFTY', $dir, CarbonImmutable::parse('2026-06-'.$this->day++), '1d', stop: $stop);

        return new CallOutcome($call, $outcome, $regime, priceAt: 100.0, retClose: $retClose, holdingBars: 5);
    }

    public function test_overall_plus_per_regime_split(): void
    {
        $score = $this->scorecard()->build('ABC Trader', [
            $this->outcome(Direction::Bull, Regime::TrendingUp, Outcome::Correct, 2.0),
            $this->outcome(Direction::Bull, Regime::TrendingUp, Outcome::Correct, 1.0),
            $this->outcome(Direction::Bull, Regime::TrendingUp, Outcome::Incorrect, -1.0),
            $this->outcome(Direction::Bull, Regime::RangeBound, Outcome::Incorrect, -1.0),
            $this->outcome(Direction::Bear, Regime::RangeBound, Outcome::Correct, -2.0), // bear, price fell → win
        ]);

        $this->assertSame('ABC Trader', $score->subject);
        $this->assertSame(MetricBasis::Percent, $score->overall->basis); // no stops → percent
        $this->assertSame(5, $score->overall->sample);
        $this->assertSame(60.0, $score->overall->winRate); // 3 of 5

        // The point: the regime split.
        $this->assertCount(2, $score->byRegime);
        $trending = $score->byRegime[0];
        $range = $score->byRegime[1];
        $this->assertSame(Regime::TrendingUp, $trending->regime);
        $this->assertEqualsWithDelta(66.67, $trending->metrics->winRate, 0.01); // 2 of 3
        $this->assertSame(Regime::RangeBound, $range->regime);
        $this->assertSame(50.0, $range->metrics->winRate); // 1 of 2
    }

    public function test_auto_detects_r_basis_when_every_scored_call_has_a_stop(): void
    {
        $score = $this->scorecard()->build('Stop Trader', [
            $this->outcome(Direction::Bull, Regime::TrendingUp, Outcome::Correct, 4.0, stop: 98.0),   // risk 2% → +2R
            $this->outcome(Direction::Bull, Regime::TrendingUp, Outcome::Incorrect, -2.0, stop: 98.0), // -1R
        ]);

        $this->assertSame(MetricBasis::RMultiple, $score->overall->basis);
        $this->assertSame(2.0, $score->overall->profitFactor); // +2R / 1R
    }
}
