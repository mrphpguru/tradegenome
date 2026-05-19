<?php

namespace Tests\Feature\Domain\Migration;

use App\Domain\Migration\Services\LegacyStrategyProvisioner;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Domain\Trades\Enums\TradeSide;
use App\Domain\Trades\Enums\TradeStatus;
use App\Domain\Trades\Models\Trade;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LegacyStrategyProvisionerTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_with_legacy_trades_gets_strategy_provisioned(): void
    {
        $user = User::factory()->create();
        $this->legacyTrade($user, openedAt: '2026-03-15 10:00:00');

        $result = app(LegacyStrategyProvisioner::class)->provisionFor($user);

        $this->assertSame('created', $result['action']);
        $this->assertNotNull($result['strategy_id']);

        $strategy = Strategy::query()->find($result['strategy_id']);
        $this->assertSame('Legacy Trades', $strategy->name);
        $this->assertSame($user->id, $strategy->user_id);

        $version = StrategyVersion::query()->where('strategy_id', $strategy->id)->first();
        $this->assertNotNull($version);
        $this->assertSame(1, $version->version_number);
        $this->assertTrue((bool) $version->is_active);
        $this->assertSame('2026-03-15 10:00:00', $version->effective_from->format('Y-m-d H:i:s'));
    }

    public function test_user_without_legacy_trades_is_skipped(): void
    {
        $user = User::factory()->create();

        $result = app(LegacyStrategyProvisioner::class)->provisionFor($user);

        $this->assertSame('no_legacy_trades', $result['action']);
        $this->assertNull($result['strategy_id']);
        $this->assertSame(0, Strategy::query()->where('user_id', $user->id)->count());
    }

    public function test_provisioning_is_idempotent(): void
    {
        $user = User::factory()->create();
        $this->legacyTrade($user, openedAt: '2026-02-01 09:00:00');

        $first  = app(LegacyStrategyProvisioner::class)->provisionFor($user);
        $second = app(LegacyStrategyProvisioner::class)->provisionFor($user);
        $third  = app(LegacyStrategyProvisioner::class)->provisionFor($user);

        $this->assertSame('created', $first['action']);
        $this->assertSame('already_exists', $second['action']);
        $this->assertSame('already_exists', $third['action']);
        $this->assertSame($first['strategy_id'], $second['strategy_id']);
        $this->assertSame($first['strategy_id'], $third['strategy_id']);

        // Exactly one strategy, exactly one version
        $this->assertSame(1, Strategy::query()->where('user_id', $user->id)->count());
        $this->assertSame(1, StrategyVersion::query()->where('strategy_id', $first['strategy_id'])->count());
    }

    public function test_provision_all_handles_mixed_users(): void
    {
        $withTrades1 = User::factory()->create();
        $withTrades2 = User::factory()->create();
        $without     = User::factory()->create();

        $this->legacyTrade($withTrades1, openedAt: '2026-01-10 09:00:00');
        $this->legacyTrade($withTrades2, openedAt: '2026-04-05 11:00:00');

        $results = app(LegacyStrategyProvisioner::class)->provisionAll();

        // Provisioner only walks users with legacy trades; "without" is excluded
        $this->assertSame(2, $results->count());
        $userIds = $results->pluck('user.id')->all();
        $this->assertContains($withTrades1->id, $userIds);
        $this->assertContains($withTrades2->id, $userIds);
        $this->assertNotContains($without->id, $userIds);
    }

    private function legacyTrade(
        User $user,
        string $openedAt,
        ?string $closedAt = null,
        TradeStatus $status = TradeStatus::Closed,
        string $entryPrice = '100',
        ?string $exitPrice = '110',
        string $pnl = '100',
    ): Trade {
        return Trade::create([
            'user_id'     => $user->id,
            'symbol'      => 'NIFTY',
            'market'      => Market::NSE->value,
            'side'        => TradeSide::Buy->value,
            'quantity'    => '10',
            'entry_price' => $entryPrice,
            'exit_price'  => $exitPrice,
            'pnl'         => $pnl,
            'status'      => $status->value,
            'opened_at'   => CarbonImmutable::parse($openedAt),
            'closed_at'   => $closedAt !== null ? CarbonImmutable::parse($closedAt) : null,
        ]);
    }
}
