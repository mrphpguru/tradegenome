<?php

namespace Tests\Feature\Domain\Analytics\Queries;

use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Queries\TradeCardsForDay;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TradeCardsForDayTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;
    private string $tz = 'Asia/Kolkata';

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['timezone' => $this->tz]);
        $this->version = $this->makeStrategyVersion($this->user);
    }

    public function test_a_standalone_execution_renders_as_one_card_labelled_symbol_and_direction(): void
    {
        $this->closedExecution('2026-05-10 10:00:00', '180', symbol: 'NIFTY', direction: Direction::Long);

        $cards = $this->runQuery('2026-05-10');

        $this->assertCount(1, $cards);
        $card = $cards[0];
        $this->assertFalse($card->isGroup());
        $this->assertSame('NIFTY long', $card->label);
        $this->assertSame('long', $card->glyph);
        $this->assertSame(1, $card->legCount);
        $this->assertSame(180.0, (float) $card->netPnl);
    }

    public function test_a_grouped_structure_renders_as_one_card_with_label_and_aggregated_pnl(): void
    {
        $group = ExecutionGroup::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'label'               => 'Long Synthetic NIFTY',
            'decided_at'          => CarbonImmutable::parse('2026-05-10 09:00:00', $this->tz)->utc(),
        ]);

        $this->closedExecution('2026-05-10 10:00:00', '320', symbol: 'NIFTY 25000 CE', groupId: $group->id);
        $this->closedExecution('2026-05-10 10:05:00', '-90', symbol: 'NIFTY 25000 PE', groupId: $group->id);
        $this->closedExecution('2026-05-10 14:30:00', '150', symbol: 'NIFTY 25500 CE', groupId: $group->id);

        $cards = $this->runQuery('2026-05-10');

        $this->assertCount(1, $cards);
        $card = $cards[0];
        $this->assertTrue($card->isGroup());
        $this->assertSame('Long Synthetic NIFTY', $card->label);
        $this->assertSame('group', $card->glyph);
        $this->assertSame(3, $card->legCount);
        $this->assertSame(380.0, (float) $card->netPnl);
        $this->assertSame($group->id, $card->executionGroupId);
    }

    public function test_mixed_day_returns_groups_alongside_standalones_chronologically(): void
    {
        $group = ExecutionGroup::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'label'               => 'Iron Condor',
            'decided_at'          => CarbonImmutable::parse('2026-05-10 11:00:00', $this->tz)->utc(),
        ]);

        $this->closedExecution('2026-05-10 09:30:00', '50', symbol: 'BANKNIFTY');  // standalone, earliest
        $this->closedExecution('2026-05-10 13:30:00', '100', symbol: 'IC PE', groupId: $group->id);
        $this->closedExecution('2026-05-10 14:00:00', '-30', symbol: 'IC CE', groupId: $group->id);
        $this->closedExecution('2026-05-10 15:00:00', '90', symbol: 'CRUDEOIL');  // standalone, latest

        $cards = $this->runQuery('2026-05-10');

        $this->assertCount(3, $cards);
        $this->assertSame('BANKNIFTY long', $cards[0]->label);
        $this->assertSame('Iron Condor', $cards[1]->label);
        $this->assertSame('CRUDEOIL long', $cards[2]->label);
    }

    public function test_unreviewed_leg_count_rolls_up_across_a_group(): void
    {
        $group = ExecutionGroup::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'label'               => 'Structure',
            'decided_at'          => CarbonImmutable::parse('2026-05-10 09:00:00', $this->tz)->utc(),
        ]);

        $reviewed   = $this->closedExecution('2026-05-10 10:00:00', '100', groupId: $group->id);
        $unreviewed = $this->closedExecution('2026-05-10 10:05:00', '-20', groupId: $group->id);
        $this->submittedReview($reviewed);
        // unreviewed → no review created

        $cards = $this->runQuery('2026-05-10');

        $this->assertCount(1, $cards);
        $card = $cards[0];
        $this->assertSame(1, $card->unreviewedLegCount);
        $this->assertSame(2, $card->totalLegCount);
        $this->assertFalse($card->isFullyReviewed());
    }

    public function test_avg_r_is_the_arithmetic_mean_across_legs(): void
    {
        $group = ExecutionGroup::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'label'               => 'Three-leg',
            'decided_at'          => CarbonImmutable::parse('2026-05-10 09:00:00', $this->tz)->utc(),
        ]);

        $this->closedExecution('2026-05-10 10:00:00', '100', r: '1.00', groupId: $group->id);
        $this->closedExecution('2026-05-10 10:05:00', '200', r: '2.00', groupId: $group->id);
        $this->closedExecution('2026-05-10 10:10:00', '300', r: '3.00', groupId: $group->id);

        $cards = $this->runQuery('2026-05-10');

        $this->assertCount(1, $cards);
        $this->assertSame(2.00, (float) $cards[0]->avgR);
    }

    public function test_only_executions_closed_on_the_requested_day_are_included(): void
    {
        $group = ExecutionGroup::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'label'               => 'Spanning trade',
            'decided_at'          => CarbonImmutable::parse('2026-05-09 09:00:00', $this->tz)->utc(),
        ]);

        // Two legs closed on May 10, two on May 11 — same group.
        $this->closedExecution('2026-05-10 10:00:00', '100', groupId: $group->id);
        $this->closedExecution('2026-05-10 11:00:00', '50', groupId: $group->id);
        $this->closedExecution('2026-05-11 09:30:00', '-20', groupId: $group->id);
        $this->closedExecution('2026-05-11 09:45:00', '70', groupId: $group->id);

        $may10 = $this->runQuery('2026-05-10');
        $may11 = $this->runQuery('2026-05-11');

        $this->assertCount(1, $may10);
        $this->assertSame(2, $may10[0]->legCount);
        $this->assertSame(150.0, (float) $may10[0]->netPnl);

        $this->assertCount(1, $may11);
        $this->assertSame(2, $may11[0]->legCount);
        $this->assertSame(50.0, (float) $may11[0]->netPnl);
    }

    /** Fixtures ----------------------------------------------- */

    private function runQuery(string $tradingDate): array
    {
        return (new TradeCardsForDay)->run(
            tradingDate: $tradingDate,
            scope: new Scope($this->user->id),
            timezone: $this->tz,
        );
    }

    private function closedExecution(
        string $closedAtIst,
        string $pnl,
        string $symbol = 'NIFTY',
        ?int $groupId = null,
        ?string $r = '1.0',
        Direction $direction = Direction::Long,
    ): StrategyExecution {
        $closed = CarbonImmutable::parse($closedAtIst, $this->tz)->utc();

        return StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'execution_group_id'  => $groupId,
            'symbol'              => $symbol,
            'market'              => Market::NSE->value,
            'direction'           => $direction->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => $pnl,
            'realized_r'          => $r,
            'planned_at'          => $closed->subHour(),
            'opened_at'           => $closed->subHour(),
            'closed_at'           => $closed,
        ]);
    }

    private function submittedReview(StrategyExecution $exec): void
    {
        $review = ExecutionReview::create([
            'user_id'               => $exec->user_id,
            'strategy_execution_id' => $exec->id,
            'strategy_version_id'   => $exec->strategy_version_id,
            'status'                => 'submitted',
            'first_submitted_at'    => $exec->closed_at,
            'last_submitted_at'     => $exec->closed_at,
        ]);

        $version = ExecutionReviewVersion::create([
            'execution_review_id' => $review->id,
            'version_number'      => 1,
            'submitted_at'        => $exec->closed_at,
            'discipline_score'    => 80,
        ]);

        $review->update(['current_version_id' => $version->id]);
    }

    private function makeStrategyVersion(User $user): StrategyVersion
    {
        $strategy = Strategy::create(['user_id' => $user->id, 'name' => 'S'.uniqid()]);

        return StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);
    }
}
