<?php

namespace Tests\Feature\Livewire\Lab;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Livewire\Lab\BacktestWorkspace;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BacktestWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function seedCloses(array $closes): void
    {
        $ts = CarbonImmutable::parse('2026-05-14 09:15:00');
        foreach ($closes as $c) {
            MarketCandle::create([
                'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
                'granularity' => 'm1', 'contract_expiry' => '',
                'ts' => $ts, 'open' => $c, 'high' => $c, 'low' => $c, 'close' => $c, 'volume' => 1000,
            ]);
            $ts = $ts->addMinute();
        }
    }

    private function strategy(array $metadata = []): StrategyDefinition
    {
        return StrategyDefinition::create([
            'name' => 'EMA2', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1', 'created_by' => null,
            'metadata_json' => $metadata,
            'ruleset' => [
                'indicators' => ['ema2' => ['fn' => 'ema', 'input' => 'close', 'period' => 2]],
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema2']]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema2']]]],
            ],
        ]);
    }

    public function test_run_shows_the_six_headline_metrics(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses([10, 10, 15, 30, 31, 20, 19]);

        Livewire::test(BacktestWorkspace::class, ['strategy' => $this->strategy()])
            ->assertSee('Run Backtest')
            ->call('run')
            ->assertSee('Win Rate')
            ->assertSee('Profit Factor')
            ->assertSee('Expectancy')
            ->assertSee('Max Drawdown')
            ->assertSee('Net Return')
            ->assertSee('Trade Count')
            ->assertSee('Capital curve')
            ->assertSee('Trades');
    }

    public function test_claim_vs_actual_banner(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses([10, 10, 15, 30, 31, 20, 19]);

        Livewire::test(BacktestWorkspace::class, ['strategy' => $this->strategy(['claim' => ['min' => 80, 'max' => 90, 'metric' => 'win_rate']])])
            ->call('run')
            ->assertSee('Claim')
            ->assertSee('Actual')
            ->assertSee('Verdict')
            ->assertSeeInOrder(['win rate', 'Verdict']);
    }

    public function test_no_candles_shows_an_error(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(BacktestWorkspace::class, ['strategy' => $this->strategy()])
            ->call('run')
            ->assertSee('No candles for this instrument and window');
    }
}
