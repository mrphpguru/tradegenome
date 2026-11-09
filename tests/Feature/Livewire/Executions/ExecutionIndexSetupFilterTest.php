<?php

namespace Tests\Feature\Livewire\Executions;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Livewire\Executions\ExecutionIndex;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** The journal list shows each CoinDCX trade's wallet and tagged setup, and filters by them (66_TRADE_SETUP_TAG.md). */
class ExecutionIndexSetupFilterTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-sentinel-key';

    public function test_badges_and_filters(): void
    {
        Carbon::setTestNow('2026-11-09 12:00:00');
        CarbonImmutable::setTestNow('2026-11-09 12:00:00');
        $user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        $s = Strategy::create(['user_id' => $user->id, 'name' => 'CoinDCX Gold — Discretionary']);
        $v = StrategyVersion::create(['strategy_id' => $s->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now()]);
        config(['sentinel.journal.key' => self::KEY, 'sentinel.journal.user_id' => $user->id]);
        foreach ([['a', 'INR', 'ema5', 'XAUUSDT'], ['b', 'USDT', null, 'NATGASUSDT']] as [$id, $wallet, $setup, $symbol]) {
            $this->postJson('/internal/sentinel/trades/sync', array_filter([
                'key' => "dcx:{$id}", 'strategy_version_id' => $v->id, 'symbol' => $symbol, 'side' => 'long', 'wallet' => $wallet,
                'setup' => $setup, 'fills' => [['order_id' => $id, 'kind' => 'entry', 'quantity' => '1', 'price' => '100', 'fee' => '0',
                    'executed_at' => '2026-11-09T05:00:00Z']],
            ]), ['X-Sentinel-Key' => self::KEY, 'Accept' => 'application/json'])->assertOk();
        }
        $this->assertSame(2, StrategyExecution::count());

        $this->actingAs($user);
        Livewire::test(ExecutionIndex::class)
            ->assertSee('₹ INR')->assertSee('$ USDT')->assertSee('EMA5')->assertSee('setup not tagged')
            ->set('setup', 'ema5')->assertSee('XAUUSDT')->assertDontSee('NATGASUSDT')
            ->set('setup', 'untagged')->assertSee('NATGASUSDT')->assertDontSee('XAUUSDT')
            ->set('setup', '')->set('wallet', 'USDT')->assertSee('NATGASUSDT')->assertDontSee('XAUUSDT');
    }
}
