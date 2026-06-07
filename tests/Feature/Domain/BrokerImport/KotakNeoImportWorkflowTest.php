<?php

namespace Tests\Feature\Domain\BrokerImport;

use App\Domain\BrokerFeed\Contracts\BrokerExecutionFetcher;
use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoExecutionFetcher;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoPositionNormalizer;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Livewire\BrokerImport\BrokerImportWorkflow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * End-to-end fetch → compose → materialize for the Kotak Neo provider, driven
 * through the real KotakNeoExecutionFetcher + normalizer against an Http-faked
 * sidecar. Proves Kotak fills land with the correct provenance and environment —
 * the case the SmartAPI-only BrokerFetchWorkflowTest could not cover (and which
 * the previously hardcoded import source got wrong).
 */
class KotakNeoImportWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const SIDECAR = 'http://sidecar.test';

    private User $user;
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'Kotak strategy']);
        $this->version = StrategyVersion::create([
            'strategy_id' => $strategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
        ]);
        $this->actingAs($this->user);

        // Bind the REAL Kotak fetcher (talking to a faked sidecar) + a connected session.
        $this->app->instance(
            BrokerExecutionFetcher::class,
            new KotakNeoExecutionFetcher(new KotakNeoSidecarClient(self::SIDECAR, 'shhh', 5), new KotakNeoPositionNormalizer()),
        );
        $this->mock(BrokerSessionProvider::class, fn ($mock) => $mock->shouldReceive('isConnected')->andReturn(true));
    }

    public function test_kotak_fetch_labels_compose_with_the_kotak_source(): void
    {
        $this->fakePositions();

        Livewire::test(BrokerImportWorkflow::class)
            ->set('uploadMode', 'broker')
            ->set('tradingDate', '2026-05-29')
            ->call('fetchFromBroker')
            ->assertSet('step', 'compose')
            ->assertSet('importSource', 'kotak_neo_positions')
            ->assertCount('parsedRows', 1);
    }

    public function test_kotak_fetched_rows_materialize_as_live_kotak_provenance_with_a_dedup_key(): void
    {
        $this->fakePositions();

        Livewire::test(BrokerImportWorkflow::class)
            ->set('uploadMode', 'broker')
            ->set('tradingDate', '2026-05-29')
            ->call('fetchFromBroker')
            ->set('selectedRowIndexes', [0])
            ->call('newTradeFromSelected')
            ->call('setTradeStrategy', 0, (string) $this->version->id)
            ->call('import')
            ->assertSet('step', 'done');

        $execution = StrategyExecution::where('user_id', $this->user->id)->firstOrFail();
        // Provenance: the Kotak source, not SmartAPI (the bug this guards against).
        $this->assertSame('kotak_neo_positions', $execution->imported_from);
        // Environment is orthogonal to provenance — an imported live fill is still live.
        $this->assertSame(ExecutionEnvironment::Live, $execution->execution_environment);
        $this->assertNotNull($execution->dedup_key);
    }

    private function fakePositions(): void
    {
        Http::fake([
            self::SIDECAR.'/positions' => Http::response(['positions' => [[
                'symbol' => 'BANKNIFTY 48000 CALL 29 MAY NSE', 'underlying' => 'BANKNIFTY',
                'strike' => 48000, 'opt_type' => 'CALL', 'expiry' => '2026-05-29',
                'exchange' => 'NSE', 'product' => 'NRML',
                'buy_qty' => 30, 'buy_avg' => '120.00', 'sell_qty' => 30, 'sell_avg' => '150.00',
                'realized_pnl' => '900.00', 'net_qty' => 0,
            ]]], 200),
        ]);
    }
}
