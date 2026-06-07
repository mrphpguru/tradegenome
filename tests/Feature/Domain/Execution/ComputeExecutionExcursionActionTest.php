<?php

namespace Tests\Feature\Domain\Execution;

use App\Domain\Execution\Actions\ComputeExecutionExcursionAction;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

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
    }

    public function test_computes_and_persists_excursion_for_a_closed_long(): void
    {
        $execution = $this->closedLong();
        $this->bindCandles('112', '98'); // high 112, low 98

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
        $execution = $this->closedLong();
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider([])); // no data

        $result = app(ComputeExecutionExcursionAction::class)->execute($execution);

        $this->assertNull($result);
        $execution->refresh();
        $this->assertNull($execution->mfe_points);
        $this->assertNull($execution->excursion_computed_at); // unstamped → retryable
    }

    public function test_open_execution_is_ineligible(): void
    {
        $execution = $this->closedLong();
        $execution->update(['status' => ExecutionStatus::Open, 'closed_at' => null]);
        $this->bindCandles('112', '98');

        $this->assertNull(app(ComputeExecutionExcursionAction::class)->execute($execution));
        $execution->refresh();
        $this->assertNull($execution->mfe_points);
    }

    private function closedLong(): StrategyExecution
    {
        $execution = StrategyExecution::create([
            'user_id'               => $this->user->id,
            'strategy_version_id'   => $this->version->id,
            'symbol'                => 'NIFTY 23500 CALL 29 MAY NSE',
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

    private function bindCandles(string $high, string $low): void
    {
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider([
            new Candle(CarbonImmutable::parse('2026-05-29 09:25'), $low, $high, $low, $high),
            new Candle(CarbonImmutable::parse('2026-05-29 09:35'), $high, $high, $low, $low),
        ]));
    }
}
