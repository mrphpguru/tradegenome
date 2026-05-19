<?php

namespace Tests\Feature\Domain\Migration;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Migration\Enums\AnomalyKind;
use App\Domain\Migration\Services\MigrationPlanCalculator;
use App\Domain\Trades\Enums\Market;
use App\Domain\Trades\Enums\TradeSide;
use App\Domain\Trades\Enums\TradeStatus;
use App\Domain\Trades\Models\Trade;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MigrationPlanCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    public function test_clean_long_winner_produces_no_anomalies(): void
    {
        $trade = $this->legacyTrade(
            side: TradeSide::Buy,
            entry: '100', exit: '110', pnl: '100',
            status: TradeStatus::Closed,
        );

        $plan = app(MigrationPlanCalculator::class)->planFor($this->user);

        $this->assertSame(1, $plan->tradeCount());
        $this->assertFalse($plan->hasAnomalies());

        $diff = $plan->diffs[0];
        $this->assertSame($trade->id, $diff->legacy->id);
        $this->assertSame(Direction::Long, $diff->inferredDirection);
        $this->assertSame(ExecutionStatus::Closed, $diff->mappedStatus);
        $this->assertTrue($diff->willCreateEntryLeg);
        $this->assertTrue($diff->willCreateExitLeg);
        $this->assertSame('100.00000000', $diff->proposedRealizedPnl);
    }

    public function test_short_winner_inferred_correctly(): void
    {
        // sell entry at 100, buy back at 90 → short profit of 10/unit
        $this->legacyTrade(
            side: TradeSide::Sell,
            entry: '100', exit: '90', pnl: '100',
            status: TradeStatus::Closed,
        );

        $plan = app(MigrationPlanCalculator::class)->planFor($this->user);
        $diff = $plan->diffs[0];

        $this->assertFalse($plan->hasAnomalies(), 'short winner with consistent signs is clean');
        $this->assertSame(Direction::Short, $diff->inferredDirection);
    }

    public function test_open_trade_produces_no_exit_leg(): void
    {
        $this->legacyTrade(
            side: TradeSide::Buy,
            entry: '100', exit: null, pnl: null,
            status: TradeStatus::Open,
            closedAt: null,
        );

        $plan = app(MigrationPlanCalculator::class)->planFor($this->user);
        $diff = $plan->diffs[0];

        $this->assertFalse($plan->hasAnomalies());
        $this->assertTrue($diff->willCreateEntryLeg);
        $this->assertFalse($diff->willCreateExitLeg);
        $this->assertSame(ExecutionStatus::Open, $diff->mappedStatus);
    }

    public function test_anomaly_status_open_with_exit_price(): void
    {
        $this->legacyTrade(
            side: TradeSide::Buy,
            entry: '100', exit: '110', pnl: '100',
            status: TradeStatus::Open,  // ← status mismatch
            closedAt: '2026-03-15 12:00:00',
        );

        $plan = app(MigrationPlanCalculator::class)->planFor($this->user);
        $kinds = $this->anomalyKinds($plan->diffs[0]->anomalies);

        $this->assertContains(AnomalyKind::StatusOpenButExitSet, $kinds);
        $this->assertTrue($plan->hasAnomalies());
    }

    public function test_anomaly_status_closed_without_exit_price(): void
    {
        $this->legacyTrade(
            side: TradeSide::Buy,
            entry: '100', exit: null, pnl: null,
            status: TradeStatus::Closed,
            closedAt: '2026-03-15 12:00:00',
        );

        $kinds = $this->anomalyKinds(
            app(MigrationPlanCalculator::class)->planFor($this->user)->diffs[0]->anomalies,
        );

        $this->assertContains(AnomalyKind::StatusClosedButExitMissing, $kinds);
        $this->assertContains(AnomalyKind::PnlMissingOnClosedTrade, $kinds);
    }

    public function test_anomaly_zero_quantity(): void
    {
        $this->legacyTrade(
            side: TradeSide::Buy,
            quantity: '0',
            entry: '100', exit: '110', pnl: '0',
            status: TradeStatus::Closed,
        );

        $kinds = $this->anomalyKinds(
            app(MigrationPlanCalculator::class)->planFor($this->user)->diffs[0]->anomalies,
        );

        $this->assertContains(AnomalyKind::QuantityZeroOrNull, $kinds);
    }

    public function test_anomaly_direction_pnl_disagreement(): void
    {
        // Long trade where exit < entry (loss territory) but pnl is positive
        // → data corruption
        $this->legacyTrade(
            side: TradeSide::Buy,
            entry: '100', exit: '90', pnl: '50',  // exit < entry, pnl > 0 — impossible for a long
            status: TradeStatus::Closed,
        );

        $kinds = $this->anomalyKinds(
            app(MigrationPlanCalculator::class)->planFor($this->user)->diffs[0]->anomalies,
        );

        $this->assertContains(AnomalyKind::DirectionPnlDisagreement, $kinds);
    }

    public function test_short_winner_with_consistent_signs_is_clean(): void
    {
        // Short: sell high, buy back low → profit. Signs agree.
        $this->legacyTrade(
            side: TradeSide::Sell,
            entry: '100', exit: '90', pnl: '50',
            status: TradeStatus::Closed,
        );

        $kinds = $this->anomalyKinds(
            app(MigrationPlanCalculator::class)->planFor($this->user)->diffs[0]->anomalies,
        );

        $this->assertNotContains(AnomalyKind::DirectionPnlDisagreement, $kinds);
    }

    public function test_breakeven_trade_does_not_flag_disagreement(): void
    {
        // Zero pnl on a flat trade — should not trip the agreement check
        $this->legacyTrade(
            side: TradeSide::Buy,
            entry: '100', exit: '100', pnl: '0',
            status: TradeStatus::Closed,
        );

        $kinds = $this->anomalyKinds(
            app(MigrationPlanCalculator::class)->planFor($this->user)->diffs[0]->anomalies,
        );

        $this->assertNotContains(AnomalyKind::DirectionPnlDisagreement, $kinds);
    }

    public function test_anomaly_breakdown_tallies_kinds_correctly(): void
    {
        // Trade 1: status mismatch
        $this->legacyTrade(side: TradeSide::Buy, entry: '100', exit: '110', pnl: '100',
            status: TradeStatus::Open, closedAt: '2026-03-15 12:00:00');
        // Trade 2: zero qty
        $this->legacyTrade(side: TradeSide::Buy, quantity: '0', entry: '100', exit: '110', pnl: '0',
            status: TradeStatus::Closed);
        // Trade 3: clean
        $this->legacyTrade(side: TradeSide::Buy, entry: '100', exit: '110', pnl: '100',
            status: TradeStatus::Closed);

        $plan = app(MigrationPlanCalculator::class)->planFor($this->user);

        $this->assertSame(3, $plan->tradeCount());
        $this->assertSame(2, $plan->anomalyCount(), 'two trades flagged, third is clean');

        $breakdown = $plan->anomalyBreakdown();
        $this->assertArrayHasKey(AnomalyKind::StatusOpenButExitSet->value, $breakdown);
        $this->assertArrayHasKey(AnomalyKind::QuantityZeroOrNull->value, $breakdown);
        $this->assertSame(1, $breakdown[AnomalyKind::StatusOpenButExitSet->value]);
        $this->assertSame(1, $breakdown[AnomalyKind::QuantityZeroOrNull->value]);
    }

    public function test_no_writes_anywhere_during_dry_run(): void
    {
        $this->legacyTrade(side: TradeSide::Buy, entry: '100', exit: '110', pnl: '100',
            status: TradeStatus::Closed);

        // Snapshot counts before
        $executionCountBefore = \App\Domain\Execution\Models\StrategyExecution::count();
        $legCountBefore = \App\Domain\Execution\Models\TradeLeg::count();
        $strategyCountBefore = \App\Domain\Strategy\Models\Strategy::count();
        $migrationCountBefore = \App\Domain\Migration\Models\LegacyTradeMigration::count();

        app(MigrationPlanCalculator::class)->planFor($this->user);

        $this->assertSame($executionCountBefore, \App\Domain\Execution\Models\StrategyExecution::count(), 'dry-run must not create executions');
        $this->assertSame($legCountBefore, \App\Domain\Execution\Models\TradeLeg::count(), 'dry-run must not create legs');
        $this->assertSame($strategyCountBefore, \App\Domain\Strategy\Models\Strategy::count(), 'dry-run must not create strategies');
        $this->assertSame($migrationCountBefore, \App\Domain\Migration\Models\LegacyTradeMigration::count(), 'dry-run must not create mapping rows');
    }

    /** Helpers ----------------------------------------------- */

    /**
     * @param  list<\App\Domain\Migration\DTOs\MigrationAnomaly>  $anomalies
     * @return list<AnomalyKind>
     */
    private function anomalyKinds(array $anomalies): array
    {
        return array_map(fn ($a) => $a->kind, $anomalies);
    }

    private function legacyTrade(
        TradeSide $side,
        string $entry,
        ?string $exit,
        ?string $pnl,
        TradeStatus $status,
        ?string $closedAt = '2026-03-15 11:00:00',
        string $quantity = '10',
        string $openedAt = '2026-03-15 10:00:00',
    ): Trade {
        return Trade::create([
            'user_id'     => $this->user->id,
            'symbol'      => 'NIFTY',
            'market'      => Market::NSE->value,
            'side'        => $side->value,
            'quantity'    => $quantity,
            'entry_price' => $entry,
            'exit_price'  => $exit,
            'pnl'         => $pnl,
            'status'      => $status->value,
            'opened_at'   => CarbonImmutable::parse($openedAt),
            'closed_at'   => $closedAt !== null ? CarbonImmutable::parse($closedAt) : null,
        ]);
    }
}
