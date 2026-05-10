<?php

namespace Tests\Unit\Domain\Behavior;

use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Services\BehavioralSignalDetector;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Metrics\Services\ExecutionMetricsCalculator;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class BehavioralSignalDetectorTest extends TestCase
{
    public function test_detects_partial_profit_taken_and_oversized_position(): void
    {
        $execution = $this->execution(Direction::Long, plannedQuantity: '100');
        $legs = [
            $this->leg(1, LegKind::Entry, LegSide::Buy, '100', '100.00'),
            $this->leg(2, LegKind::ScaleIn, LegSide::Buy, '25', '101.00'),
            $this->leg(3, LegKind::PartialExit, LegSide::Sell, '40', '105.00'),
        ];

        $signals = $this->detect($execution, $legs);

        $partial = $this->signal($signals, BehavioralSignalType::PartialProfitTaken);
        $this->assertSame(BehavioralSignalTier::Mechanical, $partial->tier);
        $this->assertSame(BehavioralSignalSource::TradeLegs, $partial->source);
        $this->assertSame('1.00', $partial->confidence);
        $this->assertSame('40.00000000', $partial->evidence['partial_exit_quantity']);

        $oversized = $this->signal($signals, BehavioralSignalType::OversizedPosition);
        $this->assertSame(BehavioralSignalSource::ExecutionMetrics, $oversized->source);
        $this->assertSame('100.00000000', $oversized->evidence['planned_quantity']);
        $this->assertSame('125.00000000', $oversized->evidence['actual_quantity']);
    }

    public function test_long_scale_in_below_average_is_averaged_loser(): void
    {
        $signals = $this->detect($this->execution(Direction::Long), [
            $this->leg(1, LegKind::Entry, LegSide::Buy, '100', '100.00'),
            $this->leg(2, LegKind::ScaleIn, LegSide::Buy, '50', '95.00'),
        ]);

        $signal = $this->signal($signals, BehavioralSignalType::AveragedLoser);
        $this->assertSame('100.00000000', $signal->evidence['previous_average_entry']);
        $this->assertSame('95.00', $signal->evidence['scale_in_price']);
        $this->assertFalse($this->hasSignal($signals, BehavioralSignalType::ScaledWinner));
    }

    public function test_long_scale_in_above_average_is_scaled_winner(): void
    {
        $signals = $this->detect($this->execution(Direction::Long), [
            $this->leg(1, LegKind::Entry, LegSide::Buy, '100', '100.00'),
            $this->leg(2, LegKind::ScaleIn, LegSide::Buy, '50', '105.00'),
        ]);

        $this->assertTrue($this->hasSignal($signals, BehavioralSignalType::ScaledWinner));
        $this->assertFalse($this->hasSignal($signals, BehavioralSignalType::AveragedLoser));
    }

    public function test_short_scale_in_semantics_are_reversed(): void
    {
        $scaledWinnerSignals = $this->detect($this->execution(Direction::Short), [
            $this->leg(1, LegKind::Entry, LegSide::Sell, '100', '100.00'),
            $this->leg(2, LegKind::ScaleIn, LegSide::Sell, '50', '95.00'),
        ]);

        $averagedLoserSignals = $this->detect($this->execution(Direction::Short), [
            $this->leg(1, LegKind::Entry, LegSide::Sell, '100', '100.00'),
            $this->leg(2, LegKind::ScaleIn, LegSide::Sell, '50', '105.00'),
        ]);

        $this->assertTrue($this->hasSignal($scaledWinnerSignals, BehavioralSignalType::ScaledWinner));
        $this->assertFalse($this->hasSignal($scaledWinnerSignals, BehavioralSignalType::AveragedLoser));
        $this->assertTrue($this->hasSignal($averagedLoserSignals, BehavioralSignalType::AveragedLoser));
        $this->assertFalse($this->hasSignal($averagedLoserSignals, BehavioralSignalType::ScaledWinner));
    }

    public function test_missing_plan_quantity_does_not_emit_oversized_position(): void
    {
        $signals = $this->detect($this->execution(Direction::Long), [
            $this->leg(1, LegKind::Entry, LegSide::Buy, '100', '100.00'),
        ]);

        $this->assertFalse($this->hasSignal($signals, BehavioralSignalType::OversizedPosition));
    }

    private function detect(StrategyExecution $execution, array $legs): array
    {
        $metrics = (new ExecutionMetricsCalculator())->calculateFromLegs($legs, $execution->direction);

        return (new BehavioralSignalDetector())->detectForExecution($execution, $metrics, $legs);
    }

    private function execution(Direction $direction, ?string $plannedQuantity = null): StrategyExecution
    {
        return new StrategyExecution([
            'user_id' => 1,
            'strategy_version_id' => 1,
            'symbol' => 'TEST',
            'market' => 'mcx',
            'direction' => $direction->value,
            'planned_quantity' => $plannedQuantity,
            'status' => 'open',
            'planned_at' => CarbonImmutable::parse('2026-05-10 09:00:00'),
        ]);
    }

    private function leg(
        int $id,
        LegKind $kind,
        LegSide $side,
        string $quantity,
        string $price,
    ): object {
        return (object) [
            'id' => $id,
            'kind' => $kind,
            'side' => $side,
            'quantity' => $quantity,
            'price' => $price,
            'fees' => '0',
            'executed_at' => CarbonImmutable::parse('2026-05-10 09:00:00')->addMinutes($id),
        ];
    }

    private function hasSignal(array $signals, BehavioralSignalType $type): bool
    {
        foreach ($signals as $signal) {
            if ($signal->type === $type) {
                return true;
            }
        }

        return false;
    }

    private function signal(array $signals, BehavioralSignalType $type): object
    {
        foreach ($signals as $signal) {
            if ($signal->type === $type) {
                return $signal;
            }
        }

        $this->fail("Expected signal [{$type->value}] was not detected.");
    }
}
