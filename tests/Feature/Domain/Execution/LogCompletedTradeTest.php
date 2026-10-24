<?php

namespace Tests\Feature\Domain\Execution;

use App\Domain\Execution\DTOs\CompletedTradeData;
use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\DTOs\OpenExecutionData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Services\ExecutionService;
use App\Domain\Execution\Support\SentinelLink;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Livewire\Executions\LogCompletedTradeForm;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Log a completed trade (33_JOURNAL_TRADE_REVIEW.md): one execution with its entry and exit fills, USDT currency,
 * true UTC times typed in the trader's timezone, the broker's actual fees, and an unknown stop time.
 */
class LogCompletedTradeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-22 06:00:00');  // after the trade; the form refuses future times
        CarbonImmutable::setTestNow('2026-10-22 06:00:00');
    }

    private function version(string $tz = 'Asia/Kolkata'): StrategyVersion
    {
        $user = User::factory()->create(['timezone' => $tz]);
        $strategy = Strategy::create(['user_id' => $user->id, 'name' => 'CoinDCX Gold — Discretionary']);

        return StrategyVersion::create(['strategy_id' => $strategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now()]);
    }

    /** The owner's gold trade of 2026-10-21: BUY 0.50 @ 4123 at 12:18 IST, SELL 0.25 @ 4133 at 12:48, SELL 0.25 @ 4143 at 14:18. */
    private function goldTrade(StrategyVersion $v, ?string $stop = '4113'): CompletedTradeData
    {
        $at = fn (string $hm) => CarbonImmutable::parse("2026-10-21 {$hm}", 'Asia/Kolkata')->setTimezone('UTC');

        return new CompletedTradeData(
            plan: new ExecutionPlanData(userId: $v->strategy->user_id, strategyVersionId: $v->id, symbol: 'XAUUSDT', market: Market::Crypto,
                direction: Direction::Long, plannedAt: $at('12:18'), plannedQuantity: '0.50', plannedEntry: '4123', plannedStop: $stop,
                currency: 'USDT', timeBasis: StrategyExecution::TIME_BASIS_UTC, planRecorded: StrategyExecution::PLAN_RECORDED_AFTER_TRADE),
            entry: new OpenExecutionData(quantity: '0.50', price: '4123', executedAt: $at('12:18'), fees: '0.2'),
            exits: [
                ['quantity' => '0.25', 'price' => '4133', 'executedAt' => $at('12:48'), 'fees' => '0.1', 'kind' => LegKind::Exit, 'brokerOrderId' => null],
                ['quantity' => '0.25', 'price' => '4143', 'executedAt' => $at('14:18'), 'fees' => '0.1', 'kind' => LegKind::Exit, 'brokerOrderId' => null],
            ],
        );
    }

    public function test_one_trade_with_a_partial_exit_and_a_closing_exit(): void
    {
        $e = app(ExecutionService::class)->recordCompletedTrade($this->goldTrade($this->version()))->refresh();

        $this->assertSame(1, StrategyExecution::count());
        $this->assertSame(ExecutionStatus::Closed, $e->status);
        $this->assertSame(['entry', 'partial_exit', 'exit'], $e->legs->map(fn ($l) => $l->kind->value)->all());
        $this->assertSame(['buy', 'sell', 'sell'], $e->legs->map(fn ($l) => $l->side->value)->all());
        // 0.25 x 10 + 0.25 x 20 - fees 0.4 = 7.1 USDT; risk 0.5 x 10 = 5 -> 1.42 R (bcmath truncates)
        $this->assertSame('7.10000000', (string) $e->realized_pnl);
        $this->assertSame('1.42', (string) $e->realized_r);
        $this->assertSame('USDT', $e->currency);
        $this->assertSame('utc', $e->time_basis);
        $this->assertSame('after_trade', $e->plan_recorded);
        $this->assertSame('2026-10-21 06:48:00', $e->opened_at->format('Y-m-d H:i:s'));  // 12:18 IST
        $this->assertSame('2026-10-21 08:48:00', $e->closed_at->format('Y-m-d H:i:s'));  // 14:18 IST
        $this->assertSame('12:18', $e->localTime($e->opened_at)->format('H:i'));
        $this->assertTrue($e->planned_at->equalTo($e->opened_at));  // plan time = entry fill time; stop time not recorded
    }

    public function test_without_a_stop_r_stays_empty_and_partial_exits_alone_keep_the_trade_open(): void
    {
        $v = $this->version();
        $e = app(ExecutionService::class)->recordCompletedTrade($this->goldTrade($v, null))->refresh();
        $this->assertNull($e->realized_r);

        $d = $this->goldTrade($v);
        $open = app(ExecutionService::class)->recordCompletedTrade(new CompletedTradeData($d->plan, $d->entry, [$d->exits[0]]))->refresh();
        $this->assertSame(ExecutionStatus::Open, $open->status);
        $this->assertSame(['entry', 'partial_exit'], $open->legs->map(fn ($l) => $l->kind->value)->all());
    }

    public function test_exits_out_of_order_or_larger_than_the_entry_are_refused(): void
    {
        $d = $this->goldTrade($this->version());
        $this->expectException(InvalidArgumentException::class);
        new CompletedTradeData($d->plan, $d->entry, [$d->exits[1], $d->exits[0]]);
    }

    public function test_exits_closing_more_than_the_entry_are_refused(): void
    {
        $d = $this->goldTrade($this->version());
        $this->expectExceptionMessage('The exits close more than the entry opened.');
        new CompletedTradeData($d->plan, $d->entry, [$d->exits[0], $d->exits[1], $d->exits[1]]);
    }

    public function test_the_form_converts_the_traders_local_time_to_utc_and_requires_actual_fees(): void
    {
        $v = $this->version();
        $this->actingAs($v->strategy->user);
        $exit = fn ($q, $p, $t, $f) => ['quantity' => $q, 'price' => $p, 'at' => $t, 'fees' => $f, 'kind' => 'exit', 'order_id' => null];

        Livewire::test(LogCompletedTradeForm::class)
            ->set('strategy_version_id', $v->id)->set('symbol', 'xauusdt')->set('entry_quantity', '0.50')->set('entry_price', '4123')
            ->set('entry_at', '2026-10-21T12:18')
            ->set('exits', [$exit('0.25', '4133', '2026-10-21T12:48', null)])
            ->call('save')
            ->assertHasErrors(['entry_fees', 'exits.0.fees']);
        $this->assertSame(0, StrategyExecution::count());

        Livewire::test(LogCompletedTradeForm::class)
            ->set('strategy_version_id', $v->id)->set('symbol', 'xauusdt')->set('entry_quantity', '0.50')->set('entry_price', '4123')
            ->set('entry_at', '2026-10-21T12:18')->set('entry_fees', '0.2')->set('planned_stop', '4113')
            ->set('exits', [$exit('0.25', '4133', '2026-10-21T12:48', '0.1'), $exit('0.25', '4143', '2026-10-21T14:18', '0.1')])
            ->call('save')
            ->assertHasNoErrors();
        $e = StrategyExecution::firstOrFail();
        $this->assertSame(['XAUUSDT', 'crypto', 'USDT'], [$e->symbol, $e->market->value, $e->currency]);
        $this->assertSame('2026-10-21 06:48:00', $e->opened_at->format('Y-m-d H:i:s'));
        $this->assertSame(3, $e->legs()->count());
    }

    public function test_the_form_refuses_a_future_time_and_another_users_strategy(): void
    {
        $v = $this->version();
        $other = $this->version();
        $this->actingAs($v->strategy->user);
        $future = CarbonImmutable::now('Asia/Kolkata')->addHour()->format('Y-m-d\TH:i');

        Livewire::test(LogCompletedTradeForm::class)
            ->set('strategy_version_id', $v->id)->set('symbol', 'XAUUSDT')->set('entry_quantity', '1')->set('entry_price', '4123')
            ->set('entry_at', $future)->set('entry_fees', '0')->set('exits', [])
            ->call('save')->assertHasErrors(['entry_at']);

        Livewire::test(LogCompletedTradeForm::class)
            ->set('strategy_version_id', $other->id)->set('symbol', 'XAUUSDT')->set('entry_quantity', '1')->set('entry_price', '4123')
            ->set('entry_at', '2026-10-21T12:18')->set('entry_fees', '0')->set('exits', [])
            ->call('save')->assertForbidden();
        $this->assertSame(0, StrategyExecution::count());
    }

    public function test_query_parameters_prefill_the_form_from_sentinel(): void
    {
        $v = $this->version();
        $this->actingAs($v->strategy->user);
        $at = CarbonImmutable::parse('2026-10-21 12:18', 'Asia/Kolkata')->getTimestamp();

        Livewire::withQueryParams(['symbol' => 'xauusdt', 'side' => 'short', 'price' => '4123.5', 'stop' => '4130', 'at' => $at])
            ->test(LogCompletedTradeForm::class)
            ->assertSet('symbol', 'XAUUSDT')->assertSet('direction', 'short')->assertSet('entry_price', '4123.5')
            ->assertSet('planned_stop', '4130')->assertSet('entry_at', '2026-10-21T12:18')->assertSet('currency', 'USDT');
    }

    public function test_sentinel_link_and_local_time_only_for_verified_utc_trades(): void
    {
        $e = app(ExecutionService::class)->recordCompletedTrade($this->goldTrade($this->version()))->refresh();
        $this->assertSame('http://127.0.0.1:8766/?trade='.$e->id, SentinelLink::forExecution($e));
        $this->assertSame('XAUUSDT', SentinelLink::key('B-XAU_USDT'));
        $this->assertSame('XAUUSDT', SentinelLink::key('XAU-USDT'));

        $legacy = $e->replicate()->fill(['time_basis' => null]);
        $this->assertNull(SentinelLink::forExecution($legacy));
        $this->assertSame($e->opened_at->format('H:i'), $legacy->localTime($e->opened_at)->format('H:i'));  // shown as stored
    }

    public function test_the_log_page_and_the_workspace_render(): void
    {
        $v = $this->version();
        $this->actingAs($v->strategy->user);
        $this->get(route('executions.log'))->assertOk()->assertSee('Log a completed trade');
        $e = app(ExecutionService::class)->recordCompletedTrade($this->goldTrade($v))->refresh();
        $this->get(route('executions.show', $e))->assertOk()->assertSee('Analyze in Sentinel')->assertSee('P&amp;L in USDT', false)
            ->assertSee('Logged after the trade · stop time unknown')->assertSee('12:18');
    }

    public function test_the_timestamp_audit_is_read_only(): void
    {
        $e = app(ExecutionService::class)->recordCompletedTrade($this->goldTrade($this->version()))->refresh();
        $before = DB::table('trade_legs')->orderBy('id')->get()->toJson().DB::table('strategy_executions')->orderBy('id')->get()->toJson();
        $this->artisan('executions:audit-timestamps')->expectsOutputToContain('Read-only: nothing was changed.')->assertSuccessful();
        $after = DB::table('trade_legs')->orderBy('id')->get()->toJson().DB::table('strategy_executions')->orderBy('id')->get()->toJson();
        $this->assertSame($before, $after);
    }
}
