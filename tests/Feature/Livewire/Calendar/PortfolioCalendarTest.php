<?php

namespace Tests\Feature\Livewire\Calendar;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Livewire\Calendar\DayDetailPanel;
use App\Livewire\Calendar\PortfolioCalendar;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PortfolioCalendarTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;
    private string $tz = 'Asia/Kolkata';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-05-20 12:00:00', 'UTC'));  // the cases are written for "now" = May 2026
        $this->user = User::factory()->create(['timezone' => $this->tz]);
        $this->version = $this->makeStrategyVersion($this->user);
    }

    public function test_default_focused_month_is_the_last_month_with_activity(): void
    {
        // One trade closed Feb 2026, none in current month (May 2026).
        $this->closedExecution('2026-02-15 10:00:00', '150');

        $this->actingAs($this->user);
        Livewire::test(PortfolioCalendar::class)
            ->assertSet('focusedMonth', '2026-02');
    }

    public function test_default_focused_month_falls_back_to_current_when_no_activity(): void
    {
        $this->actingAs($this->user);
        Livewire::test(PortfolioCalendar::class)
            ->assertSet('focusedMonth', CarbonImmutable::now($this->tz)->format('Y-m'));
    }

    public function test_previous_and_next_month_paging(): void
    {
        $this->actingAs($this->user);
        Livewire::test(PortfolioCalendar::class, ['focusedMonth' => '2026-05'])
            ->set('focusedMonth', '2026-05')
            ->call('previousMonth')
            ->assertSet('focusedMonth', '2026-04')
            ->call('nextMonth')
            ->call('nextMonth')
            ->assertSet('focusedMonth', '2026-06');
    }

    public function test_go_to_today_jumps_to_current_month_and_selects_today(): void
    {
        $this->actingAs($this->user);

        $todayLocal = CarbonImmutable::now($this->tz);

        Livewire::test(PortfolioCalendar::class)
            ->set('focusedMonth', '2024-01')
            ->call('goToToday')
            ->assertSet('focusedMonth', $todayLocal->format('Y-m'))
            ->assertSet('selectedDate', $todayLocal->format('Y-m-d'));
    }

    public function test_select_day_only_accepts_dates_inside_the_focused_month(): void
    {
        $this->actingAs($this->user);

        Livewire::test(PortfolioCalendar::class)
            ->set('focusedMonth', '2026-05')
            ->call('selectDay', '2026-05-15')
            ->assertSet('selectedDate', '2026-05-15')
            ->call('selectDay', '2026-04-28')
            ->assertSet('selectedDate', '2026-05-15'); // unchanged — out-of-month rejected
    }

    public function test_renders_cells_for_a_month_with_activity(): void
    {
        $this->closedExecution('2026-05-10 10:00:00', '200');
        $this->closedExecution('2026-05-15 11:00:00', '-50');

        $this->actingAs($this->user);
        Livewire::test(PortfolioCalendar::class, ['focusedMonth' => '2026-05'])
            ->assertOk()
            ->assertSee('May 2026');
    }

    public function test_calendar_surface_uses_only_descriptive_vocabulary(): void
    {
        // Seed enough variety that copy paths fire.
        $this->closedExecution('2026-05-10 10:00:00', '200');
        $this->closedExecution('2026-05-15 11:00:00', '-50');

        $this->actingAs($this->user);
        $component = Livewire::test(PortfolioCalendar::class, ['focusedMonth' => '2026-05'])
            ->call('selectDay', '2026-05-10');

        $forbidden = [
            'causes', 'caused', 'because', 'leads to', 'results in',
            'proves', 'shows that', 'significant', 'significantly',
            'should', 'avoid', 'always', 'never',
            'aggressive', 'reckless', 'disciplined', 'undisciplined',
            'better', 'worse', 'improvement', 'declined',
            'streak', 'chase', 'revenge', 'addict', 'overtraded',
        ];
        foreach ($forbidden as $word) {
            $component->assertDontSee($word, escape: false);
        }
    }

    public function test_day_detail_panel_renders_trade_cards_with_review_gap(): void
    {
        $this->closedExecution('2026-05-10 10:30:00', '150');

        $this->actingAs($this->user);
        Livewire::test(DayDetailPanel::class, ['date' => '2026-05-10'])
            ->assertOk()
            ->call('$refresh')
            ->assertSee('NIFTY')
            ->assertSee('review pending')
            ->assertSee('+150.00');
    }

    public function test_clicking_a_card_swaps_panel_to_group_detail_view(): void
    {
        $this->closedExecution('2026-05-10 10:30:00', '150');
        $exec = StrategyExecution::query()->where('user_id', $this->user->id)->first();

        $this->actingAs($this->user);
        Livewire::test(DayDetailPanel::class, ['date' => '2026-05-10'])
            ->call('$refresh')
            ->call('openCard', 'e:'.$exec->id)
            ->assertSet('selectedCardKey', 'e:'.$exec->id)
            ->assertSee('back to');   // back-link copy appears
    }

    public function test_closing_a_card_returns_to_day_view(): void
    {
        $this->closedExecution('2026-05-10 10:30:00', '150');
        $exec = StrategyExecution::query()->where('user_id', $this->user->id)->first();

        $this->actingAs($this->user);
        Livewire::test(DayDetailPanel::class, ['date' => '2026-05-10'])
            ->call('$refresh')
            ->call('openCard', 'e:'.$exec->id)
            ->call('closeCard')
            ->assertSet('selectedCardKey', '');
    }

    public function test_strategy_filter_hides_other_strategies_activity_from_the_grid(): void
    {
        $otherStrategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'Other strategy']);
        $otherVersion = StrategyVersion::create([
            'strategy_id'    => $otherStrategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);

        $this->closedExecution('2026-05-10 10:00:00', '200');                                          // primary strategy
        $this->closedExecution('2026-05-15 11:00:00', '999', strategyVersionId: $otherVersion->id);    // other strategy

        $this->actingAs($this->user);
        Livewire::test(PortfolioCalendar::class, ['focusedMonth' => '2026-05'])
            ->set('selectedStrategyId', $this->version->strategy_id)
            ->assertSee('+200.00')
            ->assertDontSee('999.00');
    }

    public function test_changing_the_strategy_filter_clears_the_selected_day(): void
    {
        $other = Strategy::create(['user_id' => $this->user->id, 'name' => 'Other']);

        $this->actingAs($this->user);
        Livewire::test(PortfolioCalendar::class, ['focusedMonth' => '2026-05'])
            ->set('selectedDate', '2026-05-10')
            ->set('selectedStrategyId', $other->id)
            ->assertSet('selectedDate', '');
    }

    public function test_paging_preserves_the_strategy_filter(): void
    {
        $other = Strategy::create(['user_id' => $this->user->id, 'name' => 'Other']);

        $this->actingAs($this->user);
        Livewire::test(PortfolioCalendar::class, ['focusedMonth' => '2026-05'])
            ->set('selectedStrategyId', $other->id)
            ->call('nextMonth')
            ->assertSet('focusedMonth', '2026-06')
            ->assertSet('selectedStrategyId', $other->id)
            ->call('previousMonth')
            ->assertSet('selectedStrategyId', $other->id);
    }

    public function test_day_panel_under_a_strategy_filter_only_shows_that_strategys_trades(): void
    {
        $otherStrategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'Other']);
        $otherVersion = StrategyVersion::create([
            'strategy_id'    => $otherStrategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);

        // Same day, two strategies.
        $this->closedExecution('2026-05-10 10:00:00', '200');
        $this->closedExecution('2026-05-10 11:00:00', '999', strategyVersionId: $otherVersion->id);

        $this->actingAs($this->user);
        Livewire::test(DayDetailPanel::class, [
            'date'       => '2026-05-10',
            'strategyId' => $this->version->strategy_id,
        ])
            ->call('$refresh')
            ->assertSee('+200.00')
            ->assertDontSee('+999.00');
    }

    public function test_day_detail_panel_renders_empty_state_when_no_trades(): void
    {
        $this->actingAs($this->user);
        Livewire::test(DayDetailPanel::class, ['date' => '2026-05-10'])
            ->assertOk()
            ->call('$refresh')
            ->assertSee('No closed trades');
    }

    /** Fixtures ----------------------------------------------- */

    private function closedExecution(string $closedAtIst, string $pnl, ?int $strategyVersionId = null): StrategyExecution
    {
        $closed = CarbonImmutable::parse($closedAtIst, $this->tz)->utc();

        return StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $strategyVersionId ?? $this->version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => $pnl,
            'realized_r'          => '1.0',
            'planned_at'          => $closed->subHour(),
            'opened_at'           => $closed->subHour(),
            'closed_at'           => $closed,
        ]);
    }

    private function makeStrategyVersion(User $user): StrategyVersion
    {
        $strategy = Strategy::create(['user_id' => $user->id, 'name' => 'S']);

        return StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);
    }
}
