<?php

namespace Tests\Feature\Domain\BrokerImport;

use App\Domain\BrokerFeed\Contracts\BrokerExecutionFetcher;
use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\BrokerImport\DTOs\NormalizedRow;
use App\Domain\BrokerImport\Enums\BrokerSource;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Livewire\BrokerImport\BrokerImportWorkflow;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BrokerFetchWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'Feed strategy']);
        $this->version = StrategyVersion::create([
            'strategy_id' => $strategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
        ]);
        $this->actingAs($this->user);
    }

    public function test_mode_query_param_lands_on_the_fetch_tab(): void
    {
        // The sidebar "Fetch from Broker" link is /admin/broker-import?mode=broker.
        Livewire::withQueryParams(['mode' => 'broker'])
            ->test(BrokerImportWorkflow::class)
            ->assertSet('uploadMode', 'broker');
    }

    public function test_fetch_blocked_when_no_broker_is_connected(): void
    {
        $this->fakeSession(connected: false);
        $this->fakeFetcher([$this->row()]);

        Livewire::test(BrokerImportWorkflow::class)
            ->set('uploadMode', 'broker')
            ->set('tradingDate', '2026-05-20')
            ->call('fetchFromBroker')
            ->assertSet('step', 'upload')
            ->assertSet('parserError', fn ($v) => is_string($v) && str_contains($v, 'Trading API key'));
    }

    public function test_fetch_populates_compose_from_the_feed(): void
    {
        $this->fakeSession(connected: true);
        $this->fakeFetcher([$this->row('BANKNIFTY 48000 CALL 29 MAY NSE'), $this->row('BANKNIFTY 48000 PUT 29 MAY NSE')]);

        Livewire::test(BrokerImportWorkflow::class)
            ->set('uploadMode', 'broker')
            ->set('tradingDate', '2026-05-20')
            ->call('fetchFromBroker')
            ->assertSet('step', 'compose')
            ->assertSet('importSource', 'smartapi_positions')
            ->assertCount('parsedRows', 2);
    }

    public function test_fetched_rows_materialize_with_the_feed_source_and_a_dedup_key(): void
    {
        $this->fakeSession(connected: true);
        $this->fakeFetcher([$this->row('BANKNIFTY 48000 CALL 29 MAY NSE')]);

        $component = Livewire::test(BrokerImportWorkflow::class)
            ->set('uploadMode', 'broker')
            ->set('tradingDate', '2026-05-20')
            ->call('fetchFromBroker')
            ->set('selectedRowIndexes', [0])
            ->call('newTradeFromSelected')
            ->call('setTradeStrategy', 0, (string) $this->version->id)
            ->call('import')
            ->assertSet('step', 'done');

        $execution = StrategyExecution::where('user_id', $this->user->id)->firstOrFail();
        $this->assertSame('smartapi_positions', $execution->imported_from);
        $this->assertNotNull($execution->dedup_key);
        // Provenance (imported) and environment (live) are orthogonal — both hold.
        $this->assertSame(ExecutionEnvironment::Live, $execution->execution_environment);
    }

    public function test_refetching_the_same_day_flags_rows_already_imported(): void
    {
        $this->fakeSession(connected: true);
        $this->fakeFetcher([$this->row('BANKNIFTY 48000 CALL 29 MAY NSE')]);

        // First fetch + import.
        Livewire::test(BrokerImportWorkflow::class)
            ->set('uploadMode', 'broker')
            ->set('tradingDate', '2026-05-20')
            ->call('fetchFromBroker')
            ->set('selectedRowIndexes', [0])
            ->call('newTradeFromSelected')
            ->call('setTradeStrategy', 0, (string) $this->version->id)
            ->call('import')
            ->assertSet('step', 'done');

        // Re-fetch the same day — the position is recognized as already imported.
        $second = Livewire::test(BrokerImportWorkflow::class)
            ->set('uploadMode', 'broker')
            ->set('tradingDate', '2026-05-20')
            ->call('fetchFromBroker')
            ->assertSet('step', 'compose')
            ->assertSee('Nothing new to import');

        $this->assertTrue($second->get('parsedRows')[0]['already_imported']);
    }

    private function fakeSession(bool $connected): void
    {
        $this->mock(BrokerSessionProvider::class, function ($mock) use ($connected) {
            $mock->shouldReceive('isConnected')->andReturn($connected);
        });
    }

    /** @param array<int, NormalizedRow> $rows */
    private function fakeFetcher(array $rows): void
    {
        $this->mock(BrokerExecutionFetcher::class, function ($mock) use ($rows) {
            $mock->shouldReceive('fetchClosedPositions')->andReturn($rows);
            $mock->shouldReceive('source')->andReturn(BrokerSource::SmartApiPositions);
        });
    }

    private function row(string $symbol = 'BANKNIFTY 48000 CALL 29 MAY NSE'): NormalizedRow
    {
        return new NormalizedRow(
            symbolRaw: $symbol,
            underlying: 'BANKNIFTY',
            strike: 48000,
            optType: str_contains($symbol, 'PUT') ? 'PUT' : 'CALL',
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
