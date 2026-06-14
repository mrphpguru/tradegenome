<?php

namespace Tests\Feature\Domain\Validation;

use App\Console\Commands\ForwardRefreshFeedCommand;
use App\Domain\Validation\Enums\ForwardTestStatus;
use App\Domain\Validation\Models\ForwardTest;
use App\Domain\Validation\Models\ForwardTestSnapshot;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ForwardRefreshFeedTest extends TestCase
{
    use RefreshDatabase;

    private function forwardTest(string $instrument, string $granularity, ForwardTestStatus $status = ForwardTestStatus::Active): ForwardTest
    {
        $strategy = StrategyDefinition::create([
            'name' => $instrument.' study', 'instrument_scope' => [$instrument], 'timeframe' => $granularity,
            'created_by' => null, 'ruleset' => ['entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 1]]]],
        ]);

        return ForwardTest::create([
            'user_id' => User::factory()->create()->id,
            'strategy_definition_id' => $strategy->id,
            'instrument' => $instrument, 'granularity' => $granularity,
            'ruleset_snapshot' => $strategy->ruleset, 'cost_model' => [], 'starting_capital' => 100000,
            'baseline' => ['available' => false], 'warmup_bars' => 0, 'status' => $status,
            'deployed_at' => CarbonImmutable::parse('2026-05-14'),
        ]);
    }

    public function test_targets_are_distinct_with_exchange_and_front_month(): void
    {
        $this->forwardTest('NIFTY', 'm1');
        $this->forwardTest('NIFTY', 'm1');                 // duplicate scope
        $this->forwardTest('NATURALGAS', 'd1');
        $this->forwardTest('CRUDEOIL', 'd1', ForwardTestStatus::Stopped); // excluded

        $targets = app(ForwardRefreshFeedCommand::class)->targets();

        $this->assertCount(2, $targets);
        $nifty = $targets->firstWhere('instrument', 'NIFTY');
        $this->assertSame('NSE', $nifty['exchange']);
        $this->assertFalse($nifty['frontMonth']);
        $natgas = $targets->firstWhere('instrument', 'NATURALGAS');
        $this->assertSame('MCX', $natgas['exchange']);
        $this->assertTrue($natgas['frontMonth']);          // MCX futures → front-month
    }

    public function test_refresh_runs_and_advances_even_when_ingest_is_unavailable(): void
    {
        $test = $this->forwardTest('NIFTY', 'm1');

        // No InstrumentMaster / no SmartAPI in tests → ingest fails per-instrument but is
        // non-fatal; the command still advances the active tests.
        $this->artisan('forward:refresh-feed')->assertExitCode(0);

        $this->assertDatabaseHas('forward_test_snapshots', ['forward_test_id' => $test->id]);
    }

    public function test_no_active_tests_is_a_noop(): void
    {
        $this->forwardTest('NIFTY', 'm1', ForwardTestStatus::Stopped);

        $this->artisan('forward:refresh-feed')
            ->expectsOutputToContain('No active forward tests')
            ->assertExitCode(0);
    }
}
