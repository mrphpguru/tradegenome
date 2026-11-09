<?php

namespace Tests\Feature\Domain\Execution;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The wallet and the trader's setup tag on a synced CoinDCX trade (65_TWO_WALLETS.md, 66_TRADE_SETUP_TAG.md): stored
 * when sent, a newer tag replaces an older one, a sync without them changes nothing, and unknown values are refused.
 */
class BrokerTradeTagTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-sentinel-key';
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-09 10:00:00');
        CarbonImmutable::setTestNow('2026-11-09 10:00:00');
        $user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        $s = Strategy::create(['user_id' => $user->id, 'name' => 'CoinDCX Gold — Discretionary']);
        $this->version = StrategyVersion::create(['strategy_id' => $s->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now()]);
        config(['sentinel.journal.key' => self::KEY, 'sentinel.journal.user_id' => $user->id]);
    }

    private function sync(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/internal/sentinel/trades/sync', [
            'key' => 'dcx:B-XAU_USDT:2befedb1', 'strategy_version_id' => $this->version->id, 'symbol' => 'XAUUSDT', 'side' => 'long',
            'fills' => [['order_id' => '2befedb1', 'kind' => 'entry', 'quantity' => '0.002', 'price' => '4132.3', 'fee' => '0.0009',
                'executed_at' => '2026-11-09T01:46:34Z']],
            ...$extra,
        ], ['X-Sentinel-Key' => self::KEY, 'Accept' => 'application/json']);
    }

    public function test_the_wallet_and_setup_are_stored_and_can_be_changed(): void
    {
        $id = $this->sync(['wallet' => 'USDT'])->assertOk()->json('trade.id');
        $e = StrategyExecution::findOrFail($id);
        $this->assertSame(['USDT', null, null], [$e->funding_wallet, $e->sentinel_setup, $e->sentinel_setup_key]);

        $this->sync(['wallet' => 'USDT', 'setup' => 'ema5', 'setup_key' => '1794180990'])->assertOk()->assertJsonPath('trade.added', 0);
        $this->assertSame(['ema5', '1794180990'], [$e->fresh()->sentinel_setup, $e->fresh()->sentinel_setup_key]);

        $this->sync(['setup' => 'own'])->assertOk();  // re-tagged as the trader's own idea: the alert link goes
        $this->assertSame(['USDT', 'own', null], [$e->fresh()->funding_wallet, $e->fresh()->sentinel_setup, $e->fresh()->sentinel_setup_key]);

        $this->sync()->assertOk();  // a sync without a tag leaves it as it is
        $this->assertSame(['USDT', 'own'], [$e->fresh()->funding_wallet, $e->fresh()->sentinel_setup]);
    }

    public function test_unknown_wallets_and_setups_are_refused(): void
    {
        $this->sync(['wallet' => 'BTC'])->assertUnprocessable();
        $this->sync(['setup' => 'magic'])->assertUnprocessable();
        $this->assertSame(0, StrategyExecution::count());
    }
}
