<?php

namespace Tests\Feature\Domain\BrokerImport;

use App\Domain\BrokerFeed\Contracts\BrokerExecutionFetcher;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Models\BrokerSession;
use App\Domain\BrokerImport\DTOs\NormalizedRow;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrokerSyncExecutionsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_reports_each_connected_users_available_positions(): void
    {
        $connected = User::factory()->create();
        BrokerSession::create([
            'user_id' => $connected->id,
            'provider' => 'smartapi',
            'status' => BrokerSessionStatus::Active->value,
            'issued_at' => now(),
        ]);
        // A second user with no session must be skipped.
        User::factory()->create();

        $this->mock(BrokerExecutionFetcher::class, function ($mock) {
            $mock->shouldReceive('fetchClosedPositions')->andReturn([$this->row()]);
        });

        $this->artisan('broker:sync-executions --all --date=2026-05-20')
            ->expectsOutputToContain("User #{$connected->id}: 1 closed position(s) ready to import.")
            ->assertExitCode(0);
    }

    public function test_all_is_a_no_op_when_nobody_is_connected(): void
    {
        $this->mock(BrokerExecutionFetcher::class, function ($mock) {
            $mock->shouldReceive('fetchClosedPositions')->never();
        });

        $this->artisan('broker:sync-executions --all')
            ->expectsOutputToContain('No connected users')
            ->assertExitCode(0);
    }

    private function row(): NormalizedRow
    {
        return new NormalizedRow(
            symbolRaw: 'BANKNIFTY 48000 CALL 29 MAY NSE',
            underlying: 'BANKNIFTY',
            strike: 48000,
            optType: 'CALL',
            expiry: CarbonImmutable::parse('2026-05-29', 'Asia/Kolkata'),
            exchange: 'NSE',
            product: 'NRML',
            buyQty: 30,
            buyAvgPrice: '120.00',
            sellQty: 30,
            sellAvgPrice: '150.00',
            realizedPnl: '900.00',
            status: 'CLOSE',
            unparseable: false,
        );
    }
}
