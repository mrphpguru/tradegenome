<?php

namespace Tests\Feature\Console;

use App\Domain\Strategy\Models\Strategy;
use App\Domain\Trades\Enums\Market;
use App\Domain\Trades\Enums\TradeSide;
use App\Domain\Trades\Enums\TradeStatus;
use App\Domain\Trades\Models\Trade;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class MigrationProvisionStrategiesCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_provisions_strategy_for_user_with_trades(): void
    {
        $user = User::factory()->create();
        $this->legacyTrade($user);

        $exit = Artisan::call('migration:provision-strategies');
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Created: 1', $output);
        $this->assertSame(1, Strategy::query()->where('user_id', $user->id)->where('name', 'Legacy Trades')->count());
    }

    public function test_command_with_user_option_provisions_one_user(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $this->legacyTrade($userA);
        $this->legacyTrade($userB);

        $exit = Artisan::call('migration:provision-strategies', ['--user' => $userA->id]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Created: 1', $output);
        $this->assertSame(1, Strategy::query()->where('user_id', $userA->id)->count());
        $this->assertSame(0, Strategy::query()->where('user_id', $userB->id)->count());
    }

    public function test_command_with_unknown_user_fails(): void
    {
        $exit = Artisan::call('migration:provision-strategies', ['--user' => 99999]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('not found', $output);
    }

    public function test_command_handles_no_users_with_trades(): void
    {
        User::factory()->create(); // user exists but has no trades

        $exit = Artisan::call('migration:provision-strategies');
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('No users with legacy trades found', $output);
    }

    private function legacyTrade(User $user): Trade
    {
        return Trade::create([
            'user_id'     => $user->id,
            'symbol'      => 'NIFTY',
            'market'      => Market::NSE->value,
            'side'        => TradeSide::Buy->value,
            'quantity'    => '10',
            'entry_price' => '100',
            'exit_price'  => '110',
            'pnl'         => '100',
            'status'      => TradeStatus::Closed->value,
            'opened_at'   => CarbonImmutable::parse('2026-03-15 10:00:00'),
            'closed_at'   => CarbonImmutable::parse('2026-03-15 11:00:00'),
        ]);
    }
}
