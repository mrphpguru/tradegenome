<?php

namespace Tests\Feature\Domain\Execution;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Real results per setup and wallet (66_TRADE_SETUP_TAG.md): synced CoinDCX trades, tagged on sync or later by key,
 * split by setup / wallet / both through the analytics facade and the internal endpoint; untagged never guessed;
 * sample sizes always present; labels descriptive only.
 */
class SetupOutcomesTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-sentinel-key';

    private User $user;

    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-09 12:00:00');
        CarbonImmutable::setTestNow('2026-11-09 12:00:00');
        $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        $s = Strategy::create(['user_id' => $this->user->id, 'name' => 'CoinDCX Gold — Discretionary']);
        $this->version = StrategyVersion::create(['strategy_id' => $s->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now()]);
        config(['sentinel.journal.key' => self::KEY, 'sentinel.journal.user_id' => $this->user->id]);
    }

    private function h(): array
    {
        return ['X-Sentinel-Key' => self::KEY, 'Accept' => 'application/json'];
    }

    /** A closed long: +$move per unit (negative = a loss). */
    private function trade(string $id, float $move, string $wallet, ?string $setup = null): void
    {
        $body = ['key' => "dcx:B-XAU_USDT:{$id}", 'strategy_version_id' => $this->version->id, 'symbol' => 'XAUUSDT', 'side' => 'long',
            'stop' => '4090', 'wallet' => $wallet,
            'fills' => [
                ['order_id' => "{$id}a", 'kind' => 'entry', 'quantity' => '1', 'price' => '4100', 'fee' => '0', 'executed_at' => '2026-11-08T05:00:00Z'],
                ['order_id' => "{$id}b", 'kind' => 'exit', 'quantity' => '1', 'price' => (string) (4100 + $move), 'fee' => '0', 'executed_at' => '2026-11-08T06:00:00Z'],
            ]];
        if ($setup) {
            $body['setup'] = $setup;
        }
        $this->postJson('/internal/sentinel/trades/sync', $body, $this->h())->assertOk();
    }

    public function test_results_by_setup_wallet_and_both(): void
    {
        $this->trade('t1', 20, 'INR', 'ema5');
        $this->trade('t2', -10, 'USDT', 'ema5');
        $this->trade('t3', 5, 'USDT', 'emabuy');
        $this->trade('t4', -5, 'INR');

        $r = $this->getJson('/internal/sentinel/analytics/setups?from=2026-11-01&to=2026-11-09&by=setup', $this->h())->assertOk();
        $rows = collect($r->json('rows'))->keyBy('key');
        $this->assertSame([4, 1], [$r->json('total_trades'), $r->json('untagged')]);
        $this->assertSame([2, 1, 1, '10.0000', 'EMA5'], [$rows['ema5']['trades'], $rows['ema5']['wins'], $rows['ema5']['losses'],
            $rows['ema5']['total_pnl'], $rows['ema5']['label']]);
        $this->assertSame('0.5000', $rows['ema5']['win_rate']);
        $this->assertSame('1.00', $rows['emabuy']['win_rate'] === null ? null : bcadd($rows['emabuy']['win_rate'], '0', 2));
        $this->assertSame(['Not tagged', 1, false], [$rows['untagged']['label'], $rows['untagged']['trades'], $rows['untagged']['enough_data']]);
        $this->assertSame(5, $r->json('min_sample'));

        $w = collect($this->getJson('/internal/sentinel/analytics/setups?from=2026-11-01&to=2026-11-09&by=wallet', $this->h())->json('rows'))->keyBy('key');
        $this->assertSame([2, 2, '₹ INR', '$ USDT'], [$w['INR']['trades'], $w['USDT']['trades'], $w['INR']['label'], $w['USDT']['label']]);

        $both = collect($this->getJson('/internal/sentinel/analytics/setups?from=2026-11-01&to=2026-11-09&by=setup_wallet', $this->h())->json('rows'))->keyBy('key');
        $this->assertSame('EMA5 · $ USDT', $both['ema5|USDT']['label']);

        $only = $this->getJson('/internal/sentinel/analytics/setups?from=2026-11-01&to=2026-11-09&by=wallet&setup=ema5', $this->h())->json();
        $this->assertSame(2, $only['total_trades']);
    }

    public function test_an_older_trade_is_tagged_later_by_its_key_and_listed_until_then(): void
    {
        $this->trade('t9', 8, 'INR');
        $u = $this->getJson('/internal/sentinel/trades/untagged?days=14', $this->h())->assertOk()->json('trades');
        $this->assertSame(['dcx:B-XAU_USDT:t9', 'INR', 'closed'], [$u[0]['key'], $u[0]['wallet'], $u[0]['status']]);

        $this->postJson('/internal/sentinel/trades/tag', ['key' => 'dcx:B-XAU_USDT:t9', 'setup' => 'trend200'], $this->h())
            ->assertOk()->assertJsonPath('trade.setup', 'trend200');
        $this->assertSame([], $this->getJson('/internal/sentinel/trades/untagged', $this->h())->json('trades'));
        $this->postJson('/internal/sentinel/trades/tag', ['key' => 'dcx:nope', 'setup' => 'own'], $this->h())->assertNotFound();
        $this->postJson('/internal/sentinel/trades/tag', ['key' => 'dcx:B-XAU_USDT:t9', 'setup' => 'x'], $this->h())->assertUnprocessable();
    }

    public function test_a_trade_sentinel_placed_is_marked_opened_by_sentinel_auto(): void
    {
        $this->trade('t7', 4, 'INR');
        $this->postJson('/internal/sentinel/trades/tag', ['key' => 'dcx:B-XAU_USDT:t7', 'setup' => 'ngfvg', 'setup_key' => '1796039100000',
            'opened_by' => 'sentinel_auto'], $this->h())->assertOk()->assertJsonPath('trade.opened_by', 'sentinel_auto');
        $this->assertSame('sentinel_auto', StrategyExecution::query()->where('dedup_key', 'dcx:B-XAU_USDT:t7')->value('opened_by'));
        $this->postJson('/internal/sentinel/trades/tag', ['key' => 'dcx:B-XAU_USDT:t7', 'setup' => 'ngfvg', 'opened_by' => 'someone'], $this->h())
            ->assertUnprocessable();
        $this->postJson('/internal/sentinel/trades/tag', ['key' => 'dcx:B-XAU_USDT:t7', 'setup' => 'own'], $this->h())
            ->assertOk()->assertJsonPath('trade.opened_by', 'sentinel_auto');  // set once, never back to unknown
    }

    public function test_the_facade_and_descriptive_labels(): void
    {
        $this->trade('t1', 3, 'INR', 'own');
        $period = new Period(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-10'), PeriodGranularity::Custom, 't');
        $res = app(AnalyticsService::class)->setupOutcomes($period, new Scope($this->user->id), 'setup');
        $this->assertSame(['own'], array_map(fn ($r) => $r->key, $res->rows));
        $words = ['because', 'should', 'bad', 'good', 'aggressive', 'disciplined', 'tend', 'habit', 'causes', 'better', 'worse'];
        foreach ($res->rows as $row) {
            foreach ($words as $w) {
                $this->assertStringNotContainsStringIgnoringCase($w, $row->label);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        app(AnalyticsService::class)->setupOutcomes($period, new Scope($this->user->id), 'mood');
    }

    public function test_only_coindcx_trades_are_counted_by_the_endpoint(): void
    {
        $this->trade('c1', 4, 'INR', 'ema5');
        $this->trade('k1', 9, 'INR', 'ema5');
        StrategyExecution::where('dedup_key', 'dcx:B-XAU_USDT:k1')->update(['imported_from' => null]);  // another broker's trade
        $r = $this->getJson('/internal/sentinel/analytics/setups?from=2026-11-01&to=2026-11-09', $this->h())->assertOk();
        $this->assertSame([1, '4.0000'], [$r->json('total_trades'), $r->json('rows.0.total_pnl')]);
    }

    public function test_no_key_no_answer(): void
    {
        $this->getJson('/internal/sentinel/analytics/setups', ['Accept' => 'application/json'])->assertUnauthorized();
    }
}
