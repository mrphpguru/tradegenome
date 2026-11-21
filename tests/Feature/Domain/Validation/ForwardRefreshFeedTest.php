<?php

namespace Tests\Feature\Domain\Validation;

use App\Console\Commands\ForwardRefreshFeedCommand;
use App\Domain\Validation\Enums\ForwardTestStatus;
use App\Domain\Validation\Models\ForwardTest;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\Support\MarketData\SeedsCollectionPolicy;
use Tests\TestCase;

class ForwardRefreshFeedTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalInstrument, SeedsCollectionPolicy;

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

    public function test_targets_are_distinct_active_tests(): void
    {
        $this->forwardTest('NIFTY', 'm1');
        $this->forwardTest('NIFTY', 'm1');                 // duplicate scope
        $this->forwardTest('NATURALGAS', 'd1');
        $this->forwardTest('CRUDEOIL', 'd1', ForwardTestStatus::Stopped); // excluded

        $targets = app(ForwardRefreshFeedCommand::class)->targets();

        $this->assertCount(2, $targets);
        $this->assertSame(['instrument' => 'NIFTY', 'granularity' => 'm1'], $targets->firstWhere('instrument', 'NIFTY'));
        $this->assertSame(['instrument' => 'NATURALGAS', 'granularity' => 'd1'], $targets->firstWhere('instrument', 'NATURALGAS'));
    }

    public function test_an_uncollected_instrument_is_reported_and_the_tests_still_advance(): void
    {
        $test = $this->forwardTest('NIFTY', 'm1');
        $this->seedCanonicalInstrument('NIFTY');           // known, but no collection policy

        $this->artisan('forward:refresh-feed')
            ->expectsOutputToContain('NIFTY m1 has no live bars collection policy')
            ->expectsOutputToContain('0/1 instruments collected')
            ->assertExitCode(0);

        $this->assertDatabaseHas('forward_test_snapshots', ['forward_test_id' => $test->id]);
        $this->assertDatabaseCount('collection_policies', 0);  // it never adds one: what is collected is the owner's call
    }

    public function test_a_collected_instrument_is_reported_as_fed(): void
    {
        $this->forwardTest('NIFTY', 'm1');
        $this->enableLiveBars($this->seedCanonicalInstrument('NIFTY')->id);

        $this->artisan('forward:refresh-feed')
            ->expectsOutputToContain('NIFTY m1 collected by the canonical bar sync')
            ->expectsOutputToContain('1/1 instruments collected')
            ->assertExitCode(0);
    }

    public function test_no_active_tests_is_a_noop(): void
    {
        $this->forwardTest('NIFTY', 'm1', ForwardTestStatus::Stopped);

        $this->artisan('forward:refresh-feed')
            ->expectsOutputToContain('No active forward tests')
            ->assertExitCode(0);
    }
}
