<?php

namespace Tests\Feature\Domain\Account;

use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** TradeGenome Lens (docs/AiBot/TradeGenomeSentinel/97_ASK_BOT.md §7): the read routes it asks. */
class LensReadRoutesTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-sentinel-key';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-19 10:00:00');
        CarbonImmutable::setTestNow('2026-11-19 10:00:00');
        $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        config(['sentinel.journal.key' => self::KEY, 'sentinel.journal.user_id' => $this->user->id,
            'app_map' => ['local_host' => '127.0.0.1', 'services' => ['sentinel' => ['port' => 8760]]]]);
        Http::fake(['*' => Http::response(['enabled' => false, 'reason' => 'no account in tests'])]);
    }

    private function h(string $key = self::KEY): array
    {
        return ['X-Sentinel-Key' => $key, 'Accept' => 'application/json'];
    }

    private function entry(string $utc, string $type, string $amount, string $reason): array
    {
        return ['currency' => 'INR', 'transaction_type' => $type, 'amount' => $amount, 'reason' => $reason,
            'created_at' => (int) CarbonImmutable::parse($utc, 'UTC')->getTimestampMs()];
    }

    public function test_the_account_summary_splits_result_from_money_moved(): void
    {
        $this->postJson('/internal/sentinel/account/sync', [
            'broker' => 'coindcx', 'read_at' => (int) CarbonImmutable::parse('2026-11-19 09:59:00', 'UTC')->getTimestampMs(),
            'wallets' => [['currency' => 'INR', 'balance' => '37749.75']],
            'transactions' => [
                $this->entry('2026-08-31 03:05:00', 'credit', '5000', 'by_universal_wallet'),
                $this->entry('2026-09-29 07:38:00', 'credit', '45000.0', 'by_universal_wallet'),
                $this->entry('2026-09-30 10:00:00', 'debit', '11650.5', 'by_futures_order'),
                $this->entry('2026-10-02 10:00:00', 'credit', '1000.25', 'by_futures_order'),
                $this->entry('2026-10-31 19:00:00', 'debit', '2000', 'by_universal_wallet'),
                $this->entry('2026-11-18 10:00:00', 'credit', '500', 'by_futures_order'),
                $this->entry('2026-11-19 05:00:00', 'debit', '100', 'by_futures_order'),
            ],
        ], $this->h())->assertOk();

        $this->getJson('/internal/sentinel/account/summary', $this->h('wrong'))->assertUnauthorized();
        $r = $this->getJson('/internal/sentinel/account/summary', $this->h())->assertOk();
        $a = $r->json('accounts.0');

        $this->assertSame('Asia/Kolkata', $r->json('timezone'));
        $this->assertSame(['INR', '2026-08-31'], [$a['currency'], $a['since']]);
        $this->assertSame(0, bccomp($a['balance'], '37749.75', 2));
        $this->assertSame('-100.00', $a['result_today']);
        $this->assertSame('400.00', $a['result_week']);
        // the best result so far was before the September loss; inside November the deepest fall was the 100 today
        $this->assertSame(['amount' => '-10250.25', 'peak_date' => '2026-08-31'], $a['from_peak']);
        $this->assertSame('-100.00', $a['month_deepest_drop']);
        $this->assertSame('Nov 2026', $a['month']['label']);
        $this->assertSame(0, bccomp($a['month']['result'], '400', 2));
        $this->assertSame(0, bccomp($a['month']['taken_out'], '2000', 2));
        $this->assertSame(0, bccomp($a['result_total'], '-10250.25', 2));
    }

    public function test_recent_trades_newest_first_with_their_result(): void
    {
        $s = Strategy::create(['user_id' => $this->user->id, 'name' => 'CoinDCX Gold']);
        $v = StrategyVersion::create(['strategy_id' => $s->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now()]);
        foreach ([['t1', '2026-11-17T05:00:00Z', 20], ['t2', '2026-11-18T05:00:00Z', -10]] as [$id, $at, $move]) {
            $exit = CarbonImmutable::parse($at)->addHour()->toIso8601ZuluString();
            $this->postJson('/internal/sentinel/trades/sync', ['key' => "dcx:B-XAU_USDT:{$id}", 'strategy_version_id' => $v->id,
                'symbol' => 'XAUUSDT', 'side' => 'long', 'stop' => '4090', 'wallet' => 'INR', 'setup' => 'ema5',
                'fills' => [
                    ['order_id' => "{$id}a", 'kind' => 'entry', 'quantity' => '1', 'price' => '4100', 'fee' => '0', 'executed_at' => $at],
                    ['order_id' => "{$id}b", 'kind' => 'exit', 'quantity' => '1', 'price' => (string) (4100 + $move), 'fee' => '0', 'executed_at' => $exit],
                ]], $this->h())->assertOk();
        }

        $this->getJson('/internal/sentinel/trades/recent', $this->h('wrong'))->assertUnauthorized();
        $t = $this->getJson('/internal/sentinel/trades/recent?limit=5', $this->h())->assertOk()->json('trades');
        $this->assertCount(2, $t);
        $this->assertSame(['XAUUSDT', 'long', 'closed', 'ema5', 'INR'], [$t[0]['symbol'], $t[0]['direction'], $t[0]['status'], $t[0]['setup'], $t[0]['wallet']]);
        $this->assertSame(-1, bccomp($t[0]['realized_pnl'], '0', 8));
        $this->assertSame(1, bccomp($t[1]['realized_pnl'], '0', 8));
        $this->assertSame(['-1.00', '2.00'], [$t[0]['realized_r'], $t[1]['realized_r']]);
        $this->getJson('/internal/sentinel/trades/recent?limit=99', $this->h())->assertUnprocessable();
    }
}
