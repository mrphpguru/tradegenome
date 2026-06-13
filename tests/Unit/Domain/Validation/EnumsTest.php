<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Validation\Enums\ConfidenceTier;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\MetricBasis;
use App\Domain\Validation\Enums\Outcome;
use App\Domain\Validation\Enums\Regime;
use Tests\TestCase;

class EnumsTest extends TestCase
{
    public function test_direction_carries_a_sign(): void
    {
        $this->assertSame(1, Direction::Bull->sign());
        $this->assertSame(-1, Direction::Bear->sign());
    }

    public function test_only_correct_and_incorrect_are_scored(): void
    {
        $this->assertTrue(Outcome::Correct->scored());
        $this->assertTrue(Outcome::Incorrect->scored());
        $this->assertFalse(Outcome::Flat->scored());
        $this->assertFalse(Outcome::Pending->scored());
    }

    public function test_regime_known_flag_and_label(): void
    {
        $this->assertTrue(Regime::TrendingUp->isKnown());
        $this->assertFalse(Regime::Unknown->isKnown());
        $this->assertSame('Trending Up', Regime::TrendingUp->label());
    }

    public function test_metric_basis_symbol(): void
    {
        $this->assertSame('R', MetricBasis::RMultiple->symbol());
        $this->assertSame('%', MetricBasis::Percent->symbol());
    }

    public function test_confidence_tier_labels(): void
    {
        $this->assertSame('High', ConfidenceTier::High->label());
        $this->assertSame('Low', ConfidenceTier::Low->label());
    }
}
