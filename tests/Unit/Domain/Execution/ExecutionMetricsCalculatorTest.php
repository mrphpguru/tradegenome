<?php

namespace Tests\Unit\Domain\Execution;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Metrics\Services\ExecutionMetricsCalculator;
use Carbon\CarbonImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;

class ExecutionMetricsCalculatorTest extends TestCase
{
    public function test_long_execution_metrics_are_calculated_from_matched_legs(): void
    {
        $metrics = $this->calculator()->calculateFromLegs([
            $this->leg(LegKind::Entry, LegSide::Buy, '100', '100.00', '10', '2026-05-10 09:15:00'),
            $this->leg(LegKind::Exit, LegSide::Sell, '100', '105.00', '10', '2026-05-10 10:45:00'),
        ], Direction::Long);

        $this->assertSame('500.00000000', $metrics->grossPnl);
        $this->assertSame('480.00000000', $metrics->netPnl);
        $this->assertSame('20.00000000', $metrics->totalFees);
        $this->assertSame('100.00000000', $metrics->totalQuantity);
        $this->assertSame('0.00000000', $metrics->openQuantity);
        $this->assertSame('100.00000000', $metrics->closedQuantity);
        $this->assertSame(1, $metrics->winningLegsCount);
        $this->assertSame(0, $metrics->losingLegsCount);
        $this->assertSame(90, $metrics->executionDurationMinutes);
    }

    public function test_short_execution_metrics_are_side_aware(): void
    {
        $metrics = $this->calculator()->calculateFromLegs([
            $this->leg(LegKind::Entry, LegSide::Sell, '500', '825.00', '40'),
            $this->leg(LegKind::Exit, LegSide::Buy, '500', '817.20', '40'),
        ], Direction::Short);

        $this->assertSame('3900.00000000', $metrics->grossPnl);
        $this->assertSame('3820.00000000', $metrics->netPnl);
        $this->assertSame('0.00000000', $metrics->openQuantity);
        $this->assertSame('500.00000000', $metrics->closedQuantity);
        $this->assertSame(1, $metrics->winningLegsCount);
    }

    public function test_partial_exit_realizes_only_matched_closed_quantity(): void
    {
        $metrics = $this->calculator()->calculateFromLegs([
            $this->leg(LegKind::Entry, LegSide::Buy, '100', '100.00', '10'),
            $this->leg(LegKind::PartialExit, LegSide::Sell, '30', '105.00', '5'),
        ], Direction::Long);

        $this->assertSame('150.00000000', $metrics->grossPnl);
        $this->assertSame('135.00000000', $metrics->netPnl);
        $this->assertSame('100.00000000', $metrics->totalQuantity);
        $this->assertSame('70.00000000', $metrics->openQuantity);
        $this->assertSame('30.00000000', $metrics->closedQuantity);
    }

    public function test_fifo_scale_in_matching_handles_mixed_exit_results(): void
    {
        $metrics = $this->calculator()->calculateFromLegs([
            $this->leg(LegKind::Entry, LegSide::Buy, '100', '100.00', '0'),
            $this->leg(LegKind::ScaleIn, LegSide::Buy, '50', '110.00', '0'),
            $this->leg(LegKind::PartialExit, LegSide::Sell, '120', '105.00', '0'),
            $this->leg(LegKind::Exit, LegSide::Sell, '30', '108.00', '0'),
        ], Direction::Long);

        $this->assertSame('340.00000000', $metrics->grossPnl);
        $this->assertSame('340.00000000', $metrics->netPnl);
        $this->assertSame('150.00000000', $metrics->totalQuantity);
        $this->assertSame('0.00000000', $metrics->openQuantity);
        $this->assertSame('150.00000000', $metrics->closedQuantity);
        $this->assertSame(1, $metrics->winningLegsCount);
        $this->assertSame(1, $metrics->losingLegsCount);
    }

    public function test_closing_more_than_open_quantity_is_rejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Closing quantity cannot exceed open quantity.');

        $this->calculator()->calculateFromLegs([
            $this->leg(LegKind::Entry, LegSide::Buy, '10', '100.00', '0'),
            $this->leg(LegKind::Exit, LegSide::Sell, '11', '101.00', '0'),
        ], Direction::Long);
    }

    public function test_direction_flip_is_rejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Opening legs must match the execution direction.');

        $this->calculator()->calculateFromLegs([
            $this->leg(LegKind::Entry, LegSide::Buy, '10', '100.00', '0'),
            $this->leg(LegKind::ScaleIn, LegSide::Sell, '1', '99.00', '0'),
        ], Direction::Long);
    }

    private function calculator(): ExecutionMetricsCalculator
    {
        return new ExecutionMetricsCalculator();
    }

    private function leg(
        LegKind $kind,
        LegSide $side,
        string $quantity,
        string $price,
        ?string $fees,
        ?string $executedAt = null,
    ): object {
        return (object) [
            'id' => null,
            'kind' => $kind,
            'side' => $side,
            'quantity' => $quantity,
            'price' => $price,
            'fees' => $fees,
            'executed_at' => $executedAt !== null ? CarbonImmutable::parse($executedAt) : null,
        ];
    }
}
