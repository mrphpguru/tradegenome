<?php

namespace Tests\Feature\Domain\Execution;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\WorkflowEvents\Models\WorkflowEvent;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CoinDCX trades into the journal (36_COINDCX_ACCOUNT_SYNC.md P2): one trade flat to flat, synced idempotently by its
 * key and the broker order ids, actual fees, through the journal service; void keeps a trade out of the analytics.
 */
class BrokerTradeSyncTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-sentinel-key';
    private User $user;
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-24 10:00:00');
        CarbonImmutable::setTestNow('2026-10-24 10:00:00');
        $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        $s = Strategy::create(['user_id' => $this->user->id, 'name' => 'CoinDCX Gold — Discretionary']);
        $this->version = StrategyVersion::create(['strategy_id' => $s->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now()]);
        config(['sentinel.journal.key' => self::KEY, 'sentinel.journal.user_id' => $this->user->id]);
    }

    private function h(): array
    {
        return ['X-Sentinel-Key' => self::KEY, 'Accept' => 'application/json'];
    }

    private function fill(string $order, string $kind, string $qty, string $price, string $fee, string $at): array
    {
        return ['order_id' => $order, 'kind' => $kind, 'quantity' => $qty, 'price' => $price, 'fee' => $fee, 'executed_at' => $at];
    }

    /** #71 as it really happened on CoinDCX: two shorts, one buy closing both. */
    private function trade(array $fills): array
    {
        return ['key' => 'dcx:B-XAU_USDT:10462821', 'strategy_version_id' => $this->version->id, 'symbol' => 'XAUUSDT',
            'side' => 'short', 'fills' => $fills];
    }

    private function fills(): array
    {
        return [$this->fill('10462821', 'entry', '0.3', '4140.09', '0.146559', '2026-10-21T11:35:13Z'),
            $this->fill('dcd188cc', 'scale_in', '0.3', '4143.01', '0.146662554', '2026-10-21T11:40:51Z'),
            $this->fill('c0661ff9', 'exit', '0.6', '4136.12', '0.292837296', '2026-10-21T12:54:18Z')];
    }

    public function test_a_broker_trade_is_created_with_actual_fees_and_synced_idempotently(): void
    {
        $f = $this->fills();
        $id = $this->postJson('/internal/sentinel/trades/sync', $this->trade([$f[0]]), $this->h())->assertOk()
            ->assertJsonPath('trade.status', 'open')->assertJsonPath('trade.added', 1)->json('trade.id');
        $this->postJson('/internal/sentinel/trades/sync', $this->trade($f), $this->h())->assertOk()
            ->assertJsonPath('trade.id', $id)->assertJsonPath('trade.status', 'closed')->assertJsonPath('trade.added', 2);
        $this->postJson('/internal/sentinel/trades/sync', $this->trade($f), $this->h())->assertOk()
            ->assertJsonPath('trade.added', 0);  // the same trade again: nothing changes

        $e = StrategyExecution::findOrFail($id);
        $this->assertSame([ExecutionStatus::Closed, 'coindcx_futures', 'dcx:B-XAU_USDT:10462821', 'USDT', 'utc', 'after_trade'],
            [$e->status, $e->imported_from, $e->dedup_key, $e->currency, $e->time_basis, $e->plan_recorded]);
        $legs = $e->legs()->orderBy('executed_at')->get();
        $this->assertSame(['entry', 'scale_in', 'exit'], $legs->map(fn ($l) => $l->kind->value)->all());
        $this->assertSame(['10462821', 'dcd188cc', 'c0661ff9'], $legs->pluck('broker_order_id')->all());
        $this->assertFalse($legs->contains(fn ($l) => $l->fees_pending));
        // (4140.09 − 4136.12 + 4143.01 − 4136.12) × 0.3 = 3.258, minus the three actual fees 0.58605885 = 2.67194115
        $this->assertSame(0, bccomp((string) $e->realized_pnl, '2.67194115', 8));
        $this->assertSame(1, StrategyExecution::count());
    }

    public function test_a_stop_and_target_placed_after_the_entry_are_recorded_once_and_never_replaced(): void
    {
        $f = $this->fills();
        $id = $this->postJson('/internal/sentinel/trades/sync', $this->trade([$f[0]]), $this->h())->assertOk()->json('trade.id');
        $this->assertNull(StrategyExecution::findOrFail($id)->planned_stop);
        $this->postJson('/internal/sentinel/trades/sync', $this->trade([$f[0]]) + ['stop' => '4150', 'target' => '4120'], $this->h())
            ->assertOk()->assertJsonPath('trade.added', 0);
        $this->postJson('/internal/sentinel/trades/sync', $this->trade([$f[0]]) + ['stop' => '4160'], $this->h())->assertOk();
        $e = StrategyExecution::findOrFail($id);
        $this->assertSame([0, 0], [bccomp((string) $e->planned_stop, '4150', 8), bccomp((string) $e->planned_target, '4120', 8)]);
    }

    public function test_fills_that_do_not_fit_are_refused(): void
    {
        $f = $this->fills();
        $this->postJson('/internal/sentinel/trades/sync', $this->trade([$f[1]]), $this->h())->assertStatus(422);  // no entry first
        $id = $this->postJson('/internal/sentinel/trades/sync', $this->trade([$f[0]]), $this->h())->assertOk()->json('trade.id');
        $tooBig = $this->fill('zz', 'exit', '0.6', '4136', '0.1', '2026-10-21T12:00:00Z');
        $this->postJson('/internal/sentinel/trades/sync', $this->trade([$f[0], $tooBig]), $this->h())->assertStatus(422)
            ->assertJsonPath('message', 'Order zz closes 0.6; 0.30000000 is open.');
        $this->assertSame(1, StrategyExecution::findOrFail($id)->legs()->count());  // nothing half-written
        $this->postJson('/internal/sentinel/trades/sync', $this->trade([$f[0]]), ['X-Sentinel-Key' => 'wrong', 'Accept' => 'application/json'])
            ->assertUnauthorized();
    }

    public function test_void_keeps_the_trade_out_of_the_analytics_and_is_never_revived(): void
    {
        $id = $this->postJson('/internal/sentinel/trades/sync', $this->trade($this->fills()), $this->h())->assertOk()->json('trade.id');
        $this->artisan('executions:void', ['ids' => [$id], '--user' => $this->user->id, '--reason' => 'ticket entry; replaced by the CoinDCX fills'])
            ->assertSuccessful();
        $e = StrategyExecution::findOrFail($id);
        $this->assertSame([ExecutionStatus::Voided, 'ticket entry; replaced by the CoinDCX fills'], [$e->status, $e->void_reason]);
        $this->assertNotNull($e->voided_at);
        $this->assertSame(1, WorkflowEvent::query()->where('event_type', 'execution.voided')->count());
        $this->postJson('/internal/sentinel/trades/sync', $this->trade($this->fills()), $this->h())->assertOk()
            ->assertJsonPath('trade.status', 'voided')->assertJsonPath('trade.added', 0);
        $this->artisan('executions:void', ['ids' => [$id], '--user' => $this->user->id, '--reason' => 'again'])->assertFailed();
        $this->artisan('executions:void', ['ids' => [$id], '--user' => $this->user->id + 1, '--reason' => 'x'])->assertFailed();
    }
}
