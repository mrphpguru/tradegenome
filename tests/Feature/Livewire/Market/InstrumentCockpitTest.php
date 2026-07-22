<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\MarketRegime;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainStrike;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Livewire\Market\InstrumentCockpit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class InstrumentCockpitTest extends TestCase
{
    use RefreshDatabase;

    /** Surface-level forbidden vocabulary — the cockpit must stay descriptive (§0). */
    private const FORBIDDEN = [
        'because', 'should', 'aggressive', 'disciplined', 'favorable', 'reliable', 'guaranteed',
    ];

    public function test_renders_cold_start_for_a_user_with_no_history(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(InstrumentCockpit::class, ['instrument' => 'NIFTY'])
            ->assertOk()
            ->assertSee('Your status today')
            ->assertSee('Building your profile')
            ->assertDontSee('Your edge here'); // no edge section until the sample is real
    }

    public function test_cockpit_copy_contains_no_forbidden_vocabulary(): void
    {
        $this->actingAs(User::factory()->create());

        $html = Livewire::test(InstrumentCockpit::class, ['instrument' => 'NIFTY'])->html();

        foreach (self::FORBIDDEN as $word) {
            $this->assertStringNotContainsStringIgnoringCase(
                $word,
                $html,
                "Cockpit copy must not contain the interpretive/judgmental word '{$word}'.",
            );
        }
    }

    public function test_warm_state_renders_the_per_direction_edge_section(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->seedWarmNifty($user);

        $html = Livewire::test(InstrumentCockpit::class, ['instrument' => 'NIFTY'])
            ->assertOk()
            ->assertSee('Your edge here')
            ->assertSee('Long')
            ->assertSee('Short')
            ->assertSee('+1.00R')
            ->assertSee('-1.00R')
            ->assertSee('4 trades')
            ->assertSee('2 trades')
            ->html();

        foreach (self::FORBIDDEN as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $html);
        }
    }

    public function test_route_renders_full_page_with_layout(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/admin/markets/NIFTY/cockpit')
            ->assertOk()
            ->assertSee('Your status today');
    }

    public function test_view_toggle_switches_to_the_pro_layout(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(InstrumentCockpit::class, ['instrument' => 'NIFTY'])
            ->call('setView', 'pro')
            ->assertSet('view', 'pro')
            ->assertDontSee('later phase') // placeholder is gone
            ->assertSee('The market');     // Pro renders the market column
    }

    public function test_pro_view_renders_the_focused_option_chain(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->seedWarmNifty($user);
        $this->seedChainStrikes();

        $html = Livewire::test(InstrumentCockpit::class, ['instrument' => 'NIFTY'])
            ->call('setView', 'pro')
            ->assertSee('Option chain')
            ->assertSee('CW') // call wall (largest CE OI)
            ->assertSee('PW') // put wall (largest PE OI)
            ->html();

        foreach (self::FORBIDDEN as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $html);
        }
    }

    /**
     * Today classifies as Trending Up (open→close +1%); 4 long wins (+1R) and 2 short
     * losses (−1R) in that regime → sufficient sample, so the Edge section renders.
     */
    private function seedWarmNifty(User $user): void
    {
        $strategy = Strategy::create(['user_id' => $user->id, 'name' => 'S']);
        $version = StrategyVersion::create(['strategy_id' => $strategy->id, 'version_number' => 1]);

        $today = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        foreach (['09:30' => 100.0, '14:30' => 101.0] as $time => $ref) {
            OptionChainCapture::create([
                'underlying' => 'NIFTY',
                'exchange' => 'nse_fo',
                'expiry_date' => CarbonImmutable::now('Asia/Kolkata')->addDays(7)->toDateString(),
                'captured_at' => CarbonImmutable::parse($today.' '.$time, 'Asia/Kolkata'),
                'future_ref' => $ref,
                'source' => 'kotak',
            ]);
        }

        $make = function (Direction $dir, string $pnl, string $r) use ($user, $version) {
            $closedAt = CarbonImmutable::now('UTC')->subDays(2);
            StrategyExecution::create([
                'user_id' => $user->id,
                'strategy_version_id' => $version->id,
                'symbol' => 'NIFTY',
                'market' => Market::NSE->value,
                'direction' => $dir->value,
                'market_regime' => MarketRegime::TrendingUp->value,
                'status' => ExecutionStatus::Closed->value,
                'realized_pnl' => $pnl,
                'realized_r' => $r,
                'planned_at' => $closedAt->subHours(2),
                'opened_at' => $closedAt->subHour(),
                'closed_at' => $closedAt,
            ]);
        };

        foreach (range(1, 4) as $i) {
            $make(Direction::Long, '100', '1.0');
        }
        foreach (range(1, 2) as $i) {
            $make(Direction::Short, '-50', '-1.0');
        }
    }

    /** Attach ATM±5 strikes to today's latest NIFTY capture: 104 is the call wall, 96 the put wall. */
    private function seedChainStrikes(): void
    {
        $capture = OptionChainCapture::query()
            ->where('underlying', 'NIFTY')->orderByDesc('captured_at')->firstOrFail();
        $capture->update(['atm_strike' => 100]);

        foreach (range(95, 105) as $strike) {
            OptionChainStrike::create([
                'capture_id' => $capture->id,
                'strike' => $strike,
                'ce_oi' => $strike === 104 ? 9000 : 1000,
                'ce_ltp' => 10,
                'ce_volume' => 100,
                'pe_oi' => $strike === 96 ? 9000 : 1000,
                'pe_ltp' => 10,
                'pe_volume' => 100,
            ]);
        }
    }
}
