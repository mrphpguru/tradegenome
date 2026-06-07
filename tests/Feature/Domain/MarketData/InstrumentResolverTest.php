<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Services\InstrumentResolver;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InstrumentResolverTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'Resolver strategy']);
        $this->version = StrategyVersion::create([
            'strategy_id' => $strategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
        ]);
    }

    public function test_resolves_an_option_execution_by_its_coordinates(): void
    {
        $instrument = InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NFO', 'instrument_token' => '43215',
            'symbol' => 'NIFTY29MAY2623500CE', 'name' => 'NIFTY', 'instrument_type' => 'OPTIDX',
            'expiry_date' => '2026-05-29', 'strike_price' => '23500', 'option_type' => 'CE', 'lot_size' => 75,
        ]);

        $execution = $this->execution('NIFTY 23500 CALL 29 MAY NSE');

        $this->assertSame($instrument->id, app(InstrumentResolver::class)->resolve($execution)?->id);
    }

    public function test_returns_null_when_no_instrument_matches(): void
    {
        InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NFO', 'instrument_token' => '43215',
            'symbol' => 'NIFTY29MAY2623500CE', 'name' => 'NIFTY', 'instrument_type' => 'OPTIDX',
            'expiry_date' => '2026-05-29', 'strike_price' => '23500', 'option_type' => 'CE', 'lot_size' => 75,
        ]);

        // Different strike → no match.
        $execution = $this->execution('NIFTY 24000 CALL 29 MAY NSE');

        $this->assertNull(app(InstrumentResolver::class)->resolve($execution));
    }

    public function test_resolves_equity_by_exact_symbol(): void
    {
        $instrument = InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NSE', 'instrument_token' => '2885',
            'symbol' => 'RELIANCE-EQ', 'name' => 'RELIANCE', 'instrument_type' => 'EQ',
        ]);

        $execution = $this->execution('RELIANCE-EQ');

        $this->assertSame($instrument->id, app(InstrumentResolver::class)->resolve($execution)?->id);
    }

    private function execution(string $symbol): StrategyExecution
    {
        return StrategyExecution::create([
            'user_id'               => $this->user->id,
            'strategy_version_id'   => $this->version->id,
            'symbol'                => $symbol,
            'market'                => Market::NSE,
            'direction'             => Direction::Long,
            'execution_environment' => ExecutionEnvironment::Live,
            'status'                => ExecutionStatus::Closed,
            'planned_at'            => '2026-05-20 09:15:00',
            'opened_at'             => '2026-05-20 09:20:00',
            'closed_at'             => '2026-05-20 09:40:00',
        ]);
    }
}
