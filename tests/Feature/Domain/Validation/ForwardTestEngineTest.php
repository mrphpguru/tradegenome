<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\Models\ForwardTest;
use App\Domain\Validation\Models\ForwardTestSnapshot;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\ForwardTestAdvancer;
use App\Domain\Validation\Services\ForwardTestDeployer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

class ForwardTestEngineTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;
    use \Tests\Support\MarketData\SeedsCanonicalInstrument;

    /** @param float[] $closes */
    private function seedCloses(array $closes): void
    {
        $this->seedCanonicalInstrument('NIFTY');
        $ts = CarbonImmutable::parse('2026-05-14 09:15:00');
        foreach ($closes as $c) {
            $this->canonicalBarFromLegacyRow([
                'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
                'granularity' => 'm1', 'contract_expiry' => '',
                'ts' => $ts, 'open' => $c, 'high' => $c, 'low' => $c, 'close' => $c, 'volume' => 1000,
            ]);
            $ts = $ts->addMinute();
        }
    }

    private function strategy(): StrategyDefinition
    {
        return StrategyDefinition::create([
            'name' => 'Above10', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1', 'created_by' => null,
            'ruleset' => [
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 10]]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 10]]]],
            ],
        ]);
    }

    /** Same logic as strategy(), but authored as a Strategy-Builder Process (lives in process_json). */
    private function processStrategy(): StrategyDefinition
    {
        $process = new \App\Domain\Validation\Process\DTOs\StrategyProcess(
            direction: \App\Domain\Validation\Enums\Direction::Bull,
            instrument: 'NIFTY',
            timeframe: 'm1',
            steps: [
                \App\Domain\Validation\Process\DTOs\ProcessStep::enterWhen(['all' => [['left' => 'close', 'op' => 'gt', 'right' => 10]]]),
                \App\Domain\Validation\Process\DTOs\ProcessStep::exit(condition: ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 10]]]),
            ],
        );

        return StrategyDefinition::create([
            'name' => 'Above10 (process)', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1', 'created_by' => null,
            'ruleset' => [], 'process_json' => $process->toArray(),
        ]);
    }

    public function test_a_process_strategy_can_be_deployed_and_advanced_forward(): void
    {
        $this->seedCloses([9, 12, 8, 11, 9]);
        $user = User::factory()->create();
        $deployedAt = CarbonImmutable::parse('2026-05-14 09:17:00');

        $test = app(ForwardTestDeployer::class)->deploy($this->processStrategy(), $user, 100000, new CostModel, $deployedAt);

        // The process is frozen at deploy (not an empty ruleset), and the baseline still computes.
        $this->assertNotNull($test->process_snapshot);
        $this->assertTrue($test->baseline['available']);

        // The advancer runs the state-machine evaluator over the process — same post-deploy trade
        // the flat ruleset produced (enter 09:18, exit 09:19); the pre-deploy one is excluded.
        $snapshot = app(ForwardTestAdvancer::class)->advance($test, CarbonImmutable::parse('2026-05-14 09:30:00'));
        $this->assertSame(1, $snapshot->trades_completed);
        $this->assertSame(1, $snapshot->signals_to_date);
    }

    public function test_deploy_captures_baseline_then_advance_records_forward_snapshot(): void
    {
        // 09:15..09:19 — a pre-deploy trade (enter 09:16, exit 09:17) and a post-deploy trade.
        $this->seedCloses([9, 12, 8, 11, 9]);
        $user = User::factory()->create();
        $deployedAt = CarbonImmutable::parse('2026-05-14 09:17:00');

        $test = app(ForwardTestDeployer::class)->deploy($this->strategy(), $user, 100000, new CostModel, $deployedAt);

        // Baseline is the in-sample backtest before deployment.
        $this->assertTrue($test->baseline['available']);
        $this->assertGreaterThanOrEqual(1, $test->baseline['tradeCount']);

        $snapshot = app(ForwardTestAdvancer::class)->advance($test, CarbonImmutable::parse('2026-05-14 09:30:00'));

        // The post-deploy trade (enter 09:18, exit 09:19) is counted; the pre-deploy one is not.
        $this->assertSame(1, $snapshot->trades_completed);
        $this->assertSame(1, $snapshot->signals_to_date);
        $this->assertSame(3, $snapshot->bars_evaluated); // 09:17, 09:18, 09:19
        $this->assertNotNull($snapshot->deviation);
        $this->assertSame('2026-05-14', $test->fresh()->last_evaluated_at->toDateString());
    }

    public function test_an_m5_forward_test_resamples_from_the_1min_base(): void
    {
        // Only 1-min candles are stored; the m5 forward test must resample them, like the backtest.
        $this->seedCloses([9, 9, 9, 9, 9, 11, 11, 11, 11, 11, 8, 8, 8, 8, 8]);
        $user = User::factory()->create();
        $strategy = StrategyDefinition::create([
            'name' => 'Above10 m5', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm5', 'created_by' => null,
            'ruleset' => [
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 10]]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 10]]]],
            ],
        ]);

        $test = app(ForwardTestDeployer::class)->deploy($strategy, $user, 100000, new CostModel, CarbonImmutable::parse('2026-05-14 09:20:00'));
        $snapshot = app(ForwardTestAdvancer::class)->advance($test, CarbonImmutable::parse('2026-05-14 09:35:00'));

        // Resampled m5: 09:20 close 11 → enter, 09:25 close 8 → exit. One post-deploy trade.
        $this->assertSame(1, $snapshot->trades_completed);
    }

    public function test_forward_trades_lists_post_deploy_trades_read_only(): void
    {
        $this->seedCloses([9, 12, 8, 11, 9]);
        $user = User::factory()->create();
        $test = app(ForwardTestDeployer::class)->deploy($this->strategy(), $user, 100000, new CostModel, CarbonImmutable::parse('2026-05-14 09:17:00'));

        $activity = app(ForwardTestAdvancer::class)->forwardTrades($test, CarbonImmutable::parse('2026-05-14 09:30:00'));

        // Only the post-deploy trade (enter 09:18, exit 09:19); reading trades writes no snapshot.
        $this->assertCount(1, $activity['completed']);
        $this->assertSame('2026-05-14 09:18:00', $activity['completed'][0]->entryAt->toDateTimeString());
        $this->assertSame(0, ForwardTestSnapshot::where('forward_test_id', $test->id)->count());
    }

    public function test_advance_is_idempotent_per_day(): void
    {
        $this->seedCloses([9, 12, 8, 11, 9]);
        $user = User::factory()->create();
        $test = app(ForwardTestDeployer::class)->deploy($this->strategy(), $user, 100000, new CostModel, CarbonImmutable::parse('2026-05-14 09:17:00'));

        $advancer = app(ForwardTestAdvancer::class);
        $advancer->advance($test, CarbonImmutable::parse('2026-05-14 09:30:00'));
        $advancer->advance($test, CarbonImmutable::parse('2026-05-14 09:31:00'));

        $this->assertSame(1, ForwardTestSnapshot::where('forward_test_id', $test->id)->count());
    }

    public function test_latest_snapshot_returns_the_newest_across_a_ledger(): void
    {
        $this->seedCloses([9, 12, 8, 11, 9]);
        $user = User::factory()->create();
        $test = app(ForwardTestDeployer::class)->deploy($this->strategy(), $user, 100000, new CostModel, CarbonImmutable::parse('2026-05-14 09:17:00'));

        $advancer = app(ForwardTestAdvancer::class);
        $advancer->advance($test, CarbonImmutable::parse('2026-05-18 09:00:00'));
        $advancer->advance($test, CarbonImmutable::parse('2026-05-14 09:30:00'));

        $this->assertSame('2026-05-18', $test->latestSnapshot()->as_of_date->toDateString());
    }

    public function test_deploy_without_pre_deploy_data_has_no_baseline(): void
    {
        $this->seedCloses([9, 12, 8, 11, 9]); // all on 2026-05-14
        $user = User::factory()->create();

        // deploy before any candles → no in-sample data
        $test = app(ForwardTestDeployer::class)->deploy($this->strategy(), $user, 100000, new CostModel, CarbonImmutable::parse('2026-05-01 00:00:00'));

        $this->assertFalse($test->baseline['available']);
    }
}
