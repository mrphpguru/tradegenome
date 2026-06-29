<?php

namespace Tests\Feature\Domain\Execution;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\Execution\Actions\ComputeExecutionExcursionAction;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Underlying;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * MFE/MAE now reads through the canonical MarketDataRepository (Consumer Convergence) — it
 * resolves the execution's symbol to a canonical Instrument and reads stored warehouse candles,
 * with no on-demand broker fetch. These tests seed the warehouse + identity directly.
 */
class ComputeExecutionExcursionActionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'Excursion strategy']);
        $this->version = StrategyVersion::create([
            'strategy_id' => $strategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
        ]);
        $this->seedNiftyInstrument();
    }

    public function test_computes_and_persists_excursion_from_the_warehouse(): void
    {
        $execution = $this->closedLong();
        $this->seedCandles('112', '98'); // high 112, low 98 over the trade window

        $result = app(ComputeExecutionExcursionAction::class)->execute($execution);

        $this->assertNotNull($result);
        $execution->refresh();
        $this->assertSame('12.00000000', $execution->mfe_points);
        $this->assertSame('-2.00000000', $execution->mae_points);
        $this->assertSame('2.40', $execution->mfe_r);
        $this->assertSame('-0.40', $execution->mae_r);
        $this->assertNotNull($execution->excursion_computed_at);
    }

    public function test_no_candles_leaves_columns_null_and_is_retryable(): void
    {
        $execution = $this->closedLong(); // instrument onboarded, but no candles seeded in the window

        $result = app(ComputeExecutionExcursionAction::class)->execute($execution);

        $this->assertNull($result);
        $execution->refresh();
        $this->assertNull($execution->mfe_points);
        $this->assertNull($execution->excursion_computed_at); // unstamped → retryable
    }

    public function test_un_onboarded_symbol_yields_no_excursion(): void
    {
        $execution = $this->closedLong();
        $execution->update(['symbol' => 'NIFTY24MAYFUT']); // dated future — no canonical series
        $this->seedCandles('112', '98');

        $this->assertNull(app(ComputeExecutionExcursionAction::class)->execute($execution));
        $this->assertNull($execution->fresh()->mfe_points);
    }

    public function test_open_execution_is_ineligible(): void
    {
        $execution = $this->closedLong();
        $execution->update(['status' => ExecutionStatus::Open, 'closed_at' => null]);
        $this->seedCandles('112', '98');

        $this->assertNull(app(ComputeExecutionExcursionAction::class)->execute($execution));
        $this->assertNull($execution->fresh()->mfe_points);
    }

    private function seedNiftyInstrument(): void
    {
        $exchange = Exchange::create(['code' => 'NSE', 'name' => 'NSE']);
        $segment = ExchangeSegment::create([
            'exchange_id' => $exchange->id, 'code' => 'NSE_IDX', 'name' => 'NSE Index', 'kind' => 'index',
            'session_open' => '09:15:00', 'session_close' => '15:30:00',
        ]);
        $underlying = Underlying::create(['exchange_segment_id' => $segment->id, 'symbol' => 'NIFTY', 'asset_class' => 'index']);
        Instrument::create([
            'underlying_id' => $underlying->id, 'exchange_segment_id' => $segment->id,
            'kind' => Instrument::KIND_INDEX, 'symbol' => 'NIFTY', 'canonical_key' => 'NSE_IDX|NIFTY|spot',
        ]);
    }

    private function closedLong(): StrategyExecution
    {
        $execution = StrategyExecution::create([
            'user_id'               => $this->user->id,
            'strategy_version_id'   => $this->version->id,
            'symbol'                => 'NIFTY',
            'market'                => Market::NSE,
            'direction'             => Direction::Long,
            'execution_environment' => ExecutionEnvironment::Live,
            'status'                => ExecutionStatus::Closed,
            'planned_quantity'      => '30',
            'planned_entry'         => '100',
            'planned_stop'          => '95',
            'planned_at'            => '2026-05-29 09:15:00',
            'opened_at'             => '2026-05-29 09:20:00',
            'closed_at'             => '2026-05-29 09:40:00',
        ]);

        TradeLeg::create([
            'strategy_execution_id' => $execution->id, 'kind' => LegKind::Entry, 'side' => LegSide::Buy,
            'quantity' => '30', 'price' => '100', 'executed_at' => '2026-05-29 09:20:00',
        ]);
        TradeLeg::create([
            'strategy_execution_id' => $execution->id, 'kind' => LegKind::Exit, 'side' => LegSide::Sell,
            'quantity' => '30', 'price' => '105', 'executed_at' => '2026-05-29 09:40:00',
        ]);

        return $execution->fresh();
    }

    private function seedCandles(string $high, string $low): void
    {
        // Two 1-min bars inside the 09:20–09:40 window: extremes are high 112 / low 98.
        MarketCandle::create([
            'instrument' => 'NIFTY', 'segment' => 'nse_idx', 'source' => 'smartapi_historical',
            'granularity' => 'm1', 'contract_expiry' => '', 'ts' => '2026-05-29 09:25:00',
            'open' => '100', 'high' => $high, 'low' => '100', 'close' => $high, 'volume' => 100,
        ]);
        MarketCandle::create([
            'instrument' => 'NIFTY', 'segment' => 'nse_idx', 'source' => 'smartapi_historical',
            'granularity' => 'm1', 'contract_expiry' => '', 'ts' => '2026-05-29 09:35:00',
            'open' => $high, 'high' => $high, 'low' => $low, 'close' => '100', 'volume' => 100,
        ]);
    }
}
