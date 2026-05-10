<?php

namespace Tests\Unit\Domain\Execution;

use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Support\PnlCalculator;
use PHPUnit\Framework\TestCase;

class PnlCalculatorTest extends TestCase
{
    public function test_long_winner_realized_pnl_subtracts_fees(): void
    {
        $legs = [
            $this->leg(LegSide::Buy,  '100', '6850.00', '40'),  // entry: 685000 cash out
            $this->leg(LegSide::Sell, '100', '6915.00', '40'),  // exit:  691500 cash in
        ];

        // (691500 − 685000) − 80 fees = 6420
        $this->assertSame('6420.00000000', PnlCalculator::realizedFromLegs($legs));
    }

    public function test_short_winner_realized_pnl(): void
    {
        $legs = [
            $this->leg(LegSide::Sell, '500', '825.00', '40'),  // entry: 412500 in
            $this->leg(LegSide::Buy,  '500', '817.20', '40'),  // exit:  408600 out
        ];

        // 412500 − 408600 − 80 = 3820
        $this->assertSame('3820.00000000', PnlCalculator::realizedFromLegs($legs));
    }

    public function test_long_loser_realized_pnl_is_negative(): void
    {
        $legs = [
            $this->leg(LegSide::Buy,  '1250', '252.20', '40'),
            $this->leg(LegSide::Sell, '1250', '249.10', '40'),
        ];

        // (311375 − 315250) − 80 = −3955
        $this->assertSame('-3955.00000000', PnlCalculator::realizedFromLegs($legs));
    }

    public function test_legs_without_fees_are_treated_as_zero(): void
    {
        $legs = [
            $this->leg(LegSide::Buy,  '10', '100.00', null),
            $this->leg(LegSide::Sell, '10', '110.00', null),
        ];

        $this->assertSame('100.00000000', PnlCalculator::realizedFromLegs($legs));
    }

    public function test_r_multiple_for_winning_long(): void
    {
        // risk per unit = 6850 − 6820 = 30 ; total risk = 30 × 100 = 3000
        // R = 6420 / 3000 = 2.14
        $r = PnlCalculator::rMultiple('100', '6850.00', '6820.00', '6420.00');
        $this->assertSame('2.14', $r);
    }

    public function test_r_multiple_for_losing_long_is_near_minus_one(): void
    {
        // risk = 30 × 100 = 3000. realized = −3000 → R = −1.00
        $r = PnlCalculator::rMultiple('100', '6850.00', '6820.00', '-3000.00');
        $this->assertSame('-1.00', $r);
    }

    public function test_r_multiple_handles_short_where_stop_above_entry(): void
    {
        // For shorts: planned_entry < planned_stop. The calculator takes |entry − stop|.
        // entry 825, stop 829 → per-unit risk = 4. total risk = 4 × 500 = 2000.
        // realized 3820 → R = 1.91
        $r = PnlCalculator::rMultiple('500', '825.00', '829.00', '3820.00');
        $this->assertSame('1.91', $r);
    }

    public function test_r_multiple_returns_null_when_planned_values_missing(): void
    {
        $this->assertNull(PnlCalculator::rMultiple(null, '100', '90', '50'));
        $this->assertNull(PnlCalculator::rMultiple('1', null, '90', '50'));
        $this->assertNull(PnlCalculator::rMultiple('1', '100', null, '50'));
    }

    public function test_r_multiple_returns_null_when_risk_is_zero(): void
    {
        $this->assertNull(PnlCalculator::rMultiple('10', '100.00', '100.00', '50'));
    }

    public function test_is_win_and_is_loss_are_strict(): void
    {
        $this->assertTrue(PnlCalculator::isWin('0.00000001'));
        $this->assertFalse(PnlCalculator::isWin('0'));
        $this->assertTrue(PnlCalculator::isLoss('-0.00000001'));
        $this->assertFalse(PnlCalculator::isLoss('0'));
    }

    private function leg(LegSide $side, string $qty, string $price, ?string $fees): object
    {
        return (object) [
            'side'     => $side,
            'quantity' => $qty,
            'price'    => $price,
            'fees'     => $fees,
        ];
    }
}
