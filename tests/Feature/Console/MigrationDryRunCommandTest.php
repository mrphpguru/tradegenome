<?php

namespace Tests\Feature\Console;

use App\Domain\Trades\Enums\Market;
use App\Domain\Trades\Enums\TradeSide;
use App\Domain\Trades\Enums\TradeStatus;
use App\Domain\Trades\Models\Trade;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class MigrationDryRunCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_clean_data_exits_zero_with_safe_message(): void
    {
        $user = User::factory()->create();
        $this->cleanTrade($user);
        $this->cleanTrade($user);

        $exit = Artisan::call('migration:dry-run');
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("User #{$user->id}", $output);
        $this->assertStringContainsString('legacy trades: 2', $output);
        $this->assertStringContainsString('anomalies:     0', $output);
        $this->assertStringContainsString('Dry-run clean', $output);
    }

    public function test_anomalous_data_exits_nonzero_with_halt_message(): void
    {
        $user = User::factory()->create();
        $this->cleanTrade($user);
        // anomaly: closed without exit price
        Trade::create([
            'user_id'     => $user->id,
            'symbol'      => 'NIFTY',
            'market'      => Market::NSE->value,
            'side'        => TradeSide::Buy->value,
            'quantity'    => '10',
            'entry_price' => '100',
            'exit_price'  => null,
            'pnl'         => null,
            'status'      => TradeStatus::Closed->value,
            'opened_at'   => CarbonImmutable::parse('2026-03-15 10:00:00'),
            'closed_at'   => CarbonImmutable::parse('2026-03-15 11:00:00'),
        ]);

        $exit = Artisan::call('migration:dry-run', ['--user' => $user->id]);
        $output = Artisan::output();

        $this->assertSame(1, $exit, 'anomalies must cause non-zero exit per strict halting');
        $this->assertStringContainsString('status_closed_but_exit_missing', $output);
        $this->assertStringContainsString('Migration must NOT proceed', $output);
    }

    public function test_dry_run_with_no_users_returns_zero(): void
    {
        // No users with legacy trades
        User::factory()->create();

        $exit = Artisan::call('migration:dry-run');
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('No users with legacy trades', $output);
    }

    public function test_dry_run_for_unknown_user_fails(): void
    {
        $exit = Artisan::call('migration:dry-run', ['--user' => 99999]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('not found', $output);
    }

    public function test_dry_run_does_not_modify_database(): void
    {
        $user = User::factory()->create();
        $this->cleanTrade($user);

        $tradeCount = Trade::count();
        $strategyCount = \App\Domain\Strategy\Models\Strategy::count();
        $executionCount = \App\Domain\Execution\Models\StrategyExecution::count();

        Artisan::call('migration:dry-run');

        $this->assertSame($tradeCount, Trade::count());
        $this->assertSame($strategyCount, \App\Domain\Strategy\Models\Strategy::count());
        $this->assertSame($executionCount, \App\Domain\Execution\Models\StrategyExecution::count());
    }

    private function cleanTrade(User $user): Trade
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
