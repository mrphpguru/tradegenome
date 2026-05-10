<?php

namespace Tests\Feature\Domain\Execution;

use App\Domain\Execution\Actions\AbandonExecutionAction;
use App\Domain\Execution\Actions\AddLegAction;
use App\Domain\Execution\Actions\CancelExecutionAction;
use App\Domain\Execution\Actions\CloseExecutionAction;
use App\Domain\Execution\Actions\OpenExecutionAction;
use App\Domain\Execution\Actions\PlanExecutionAction;
use App\Domain\Execution\DTOs\AddLegData;
use App\Domain\Execution\DTOs\CloseExecutionData;
use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\DTOs\OpenExecutionData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Exceptions\InvalidExecutionStateTransition;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExecutionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_lifecycle_long_winner_persists_correct_pnl(): void
    {
        $version = $this->makeStrategyVersion();
        $now     = CarbonImmutable::parse('2026-05-09 09:30:00');

        $execution = app(PlanExecutionAction::class)(new ExecutionPlanData(
            userId:            $version->strategy->user_id,
            strategyVersionId: $version->id,
            symbol:            'CRUDEOIL',
            market:            Market::MCX,
            direction:         Direction::Long,
            plannedAt:         $now,
            plannedQuantity:   '100',
            plannedEntry:      '6850.00',
            plannedStop:       '6820.00',
            plannedTarget:     '6920.00',
        ));

        $this->assertSame(ExecutionStatus::Planned, $execution->status);

        $execution = app(OpenExecutionAction::class)(
            $execution,
            new OpenExecutionData(
                quantity:   '100',
                price:      '6852.00',
                executedAt: $now->addMinutes(5),
                fees:       '40',
            ),
        );

        $this->assertSame(ExecutionStatus::Open, $execution->status);
        $this->assertCount(1, $execution->legs()->get());
        $this->assertEquals(LegSide::Buy, $execution->legs()->first()->side);

        $execution = app(CloseExecutionAction::class)(
            $execution,
            new CloseExecutionData(
                price:      '6915.00',
                executedAt: $now->addHours(2),
                fees:       '40',
            ),
        );

        $execution->refresh();
        $this->assertSame(ExecutionStatus::Closed, $execution->status);
        $this->assertCount(2, $execution->legs);

        // (691500 − 685200) − 80 = 6220
        $this->assertSame('6220.00000000', (string) $execution->realized_pnl);
        // total_risk = 30 × 100 = 3000 ; R = 6220 / 3000 = 2.07
        $this->assertSame('2.07', (string) $execution->realized_r);
    }

    public function test_short_lifecycle_uses_sell_entry_and_buy_close(): void
    {
        $version = $this->makeStrategyVersion();
        $now     = CarbonImmutable::parse('2026-05-09 13:00:00');

        $execution = app(PlanExecutionAction::class)(new ExecutionPlanData(
            userId:            $version->strategy->user_id,
            strategyVersionId: $version->id,
            symbol:            'COPPER',
            market:            Market::MCX,
            direction:         Direction::Short,
            plannedAt:         $now,
            plannedQuantity:   '500',
            plannedEntry:      '825.00',
            plannedStop:       '829.00',
        ));

        $execution = app(OpenExecutionAction::class)(
            $execution,
            new OpenExecutionData(quantity: '500', price: '824.80', executedAt: $now, fees: '40'),
        );

        $entryLeg = $execution->legs()->first();
        $this->assertSame(LegSide::Sell, $entryLeg->side);
        $this->assertSame(LegKind::Entry, $entryLeg->kind);

        $execution = app(CloseExecutionAction::class)(
            $execution,
            new CloseExecutionData(price: '817.20', executedAt: $now->addHour(), fees: '40'),
        );

        $execution->refresh();
        $closingLeg = \App\Domain\Execution\Models\TradeLeg::where('strategy_execution_id', $execution->id)
            ->where('kind', LegKind::Exit->value)
            ->first();
        $this->assertNotNull($closingLeg);
        $this->assertSame(LegSide::Buy, $closingLeg->side);
        // (412400 − 408600) − 80 = 3720
        $this->assertSame('3720.00000000', (string) $execution->realized_pnl);
    }

    public function test_add_leg_records_scale_in_without_changing_status(): void
    {
        $execution = $this->openedExecution(direction: Direction::Long, qty: '100', entryPrice: '100.00');

        app(AddLegAction::class)($execution, new AddLegData(
            kind:       LegKind::ScaleIn,
            side:       LegSide::Buy,
            quantity:   '50',
            price:      '101.00',
            executedAt: CarbonImmutable::now(),
            fees:       '20',
        ));

        $execution->refresh();
        $this->assertSame(ExecutionStatus::Open, $execution->status);
        $this->assertCount(2, $execution->legs);
    }

    public function test_close_uses_open_quantity_when_quantity_omitted(): void
    {
        $execution = $this->openedExecution(direction: Direction::Long, qty: '100', entryPrice: '100.00');

        // Scale in 50 more, then partial-exit 30
        app(AddLegAction::class)($execution, new AddLegData(
            LegKind::ScaleIn, LegSide::Buy, '50', '101.00', CarbonImmutable::now(), fees: '20',
        ));
        app(AddLegAction::class)($execution, new AddLegData(
            LegKind::PartialExit, LegSide::Sell, '30', '105.00', CarbonImmutable::now(), fees: '20',
        ));

        $this->assertSame(3, \App\Domain\Execution\Models\TradeLeg::where('strategy_execution_id', $execution->id)->count(),
            'Expected 3 legs (entry + scale_in + partial_exit) before close.');

        // open qty now = 100 + 50 − 30 = 120
        $execution = app(CloseExecutionAction::class)($execution, new CloseExecutionData(
            price:      '108.00',
            executedAt: CarbonImmutable::now(),
            fees:       '20',
        ));

        // Find the closing leg by kind, not by order — model relation orders ASC by default
        $closingLeg = \App\Domain\Execution\Models\TradeLeg::where('strategy_execution_id', $execution->id)
            ->where('kind', LegKind::Exit->value)
            ->first();

        $this->assertNotNull($closingLeg, 'Expected an Exit leg to exist after close.');
        $this->assertSame('120.00000000', (string) $closingLeg->quantity);

        $execution->refresh();
        $this->assertSame('1000.00000000', (string) $execution->realized_pnl);
    }

    public function test_cannot_add_closing_leg_beyond_open_quantity(): void
    {
        $execution = $this->openedExecution(direction: Direction::Long, qty: '10', entryPrice: '100.00');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Closing quantity cannot exceed open quantity.');

        app(AddLegAction::class)($execution, new AddLegData(
            kind:       LegKind::PartialExit,
            side:       LegSide::Sell,
            quantity:   '11',
            price:      '101.00',
            executedAt: CarbonImmutable::now(),
            fees:       '0',
        ));
    }

    public function test_cannot_add_leg_that_flips_directional_thesis(): void
    {
        $execution = $this->openedExecution(direction: Direction::Long, qty: '10', entryPrice: '100.00');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Opening legs must match the execution direction.');

        app(AddLegAction::class)($execution, new AddLegData(
            kind:       LegKind::ScaleIn,
            side:       LegSide::Sell,
            quantity:   '1',
            price:      '99.00',
            executedAt: CarbonImmutable::now(),
            fees:       '0',
        ));
    }

    public function test_cannot_open_already_open_execution(): void
    {
        $execution = $this->openedExecution(direction: Direction::Long, qty: '10', entryPrice: '100');

        $this->expectException(InvalidExecutionStateTransition::class);

        app(OpenExecutionAction::class)($execution, new OpenExecutionData(
            quantity: '10', price: '100', executedAt: CarbonImmutable::now(),
        ));
    }

    public function test_cannot_cancel_open_execution(): void
    {
        $execution = $this->openedExecution(direction: Direction::Long, qty: '10', entryPrice: '100');

        $this->expectException(InvalidExecutionStateTransition::class);

        app(CancelExecutionAction::class)($execution);
    }

    public function test_can_cancel_planned_execution(): void
    {
        $version = $this->makeStrategyVersion();

        $execution = app(PlanExecutionAction::class)(new ExecutionPlanData(
            userId:            $version->strategy->user_id,
            strategyVersionId: $version->id,
            symbol:            'GOLD',
            market:            Market::MCX,
            direction:         Direction::Long,
            plannedAt:         CarbonImmutable::now(),
        ));

        $execution = app(CancelExecutionAction::class)($execution);

        $this->assertSame(ExecutionStatus::Cancelled, $execution->status);
    }

    public function test_can_abandon_open_execution(): void
    {
        $execution = $this->openedExecution(direction: Direction::Long, qty: '10', entryPrice: '100');

        $execution = app(AbandonExecutionAction::class)($execution);

        $this->assertSame(ExecutionStatus::Abandoned, $execution->status);
    }

    private function makeStrategyVersion(): StrategyVersion
    {
        $user     = User::factory()->create();
        $strategy = Strategy::create([
            'user_id' => $user->id,
            'name'    => 'Test Strategy',
        ]);
        return StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);
    }

    private function openedExecution(Direction $direction, string $qty, string $entryPrice)
    {
        $version = $this->makeStrategyVersion();
        $now     = CarbonImmutable::now();

        $execution = app(PlanExecutionAction::class)(new ExecutionPlanData(
            userId:            $version->strategy->user_id,
            strategyVersionId: $version->id,
            symbol:            'TEST',
            market:            Market::MCX,
            direction:         $direction,
            plannedAt:         $now,
            plannedQuantity:   $qty,
            plannedEntry:      $entryPrice,
            plannedStop:       (string) ((float) $entryPrice * 0.99),
        ));

        return app(OpenExecutionAction::class)($execution, new OpenExecutionData(
            quantity:   $qty,
            price:      $entryPrice,
            executedAt: $now,
            fees:       '0',
        ));
    }
}
