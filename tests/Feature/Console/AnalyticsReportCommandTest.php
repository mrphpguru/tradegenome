<?php

namespace Tests\Feature\Console;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Domain\WorkflowEvents\Models\WorkflowEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AnalyticsReportCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'Breakout']);
        $this->version = StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now()->subDays(60),
        ]);
    }

    public function test_missing_user_argument_fails_with_clear_message(): void
    {
        $exit = Artisan::call('analytics:report', ['--type' => 'behavior']);
        $this->assertSame(2, $exit, 'INVALID exit code (Command::INVALID === 2)');
        $this->assertStringContainsString('--user is required', Artisan::output());
    }

    public function test_unknown_period_fails_with_clear_message(): void
    {
        $exit = Artisan::call('analytics:report', [
            '--user' => $this->user->id,
            '--type' => 'behavior',
            '--period' => 'bogus',
        ]);
        $this->assertSame(2, $exit);
        $this->assertStringContainsString("Unknown --period value 'bogus'", Artisan::output());
    }

    public function test_behavior_report_runs_and_renders_metric_rows(): void
    {
        // Seed 3 closed executions in the last 7 days.
        for ($i = 0; $i < 3; $i++) {
            $this->closedExecution(now()->subDays($i + 1)->format('Y-m-d H:i:s'), pnl: '100');
        }

        $exit = Artisan::call('analytics:report', [
            '--user'   => $this->user->id,
            '--type'   => 'behavior',
            '--period' => 'last-30-days',
        ]);

        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('behavior', $output);
        $this->assertStringContainsString('Trade Count', $output);
        $this->assertStringContainsString('3', $output, 'trade count should be 3');
    }

    public function test_workflow_friction_report_runs(): void
    {
        // Seed 2 abandoned events
        for ($i = 0; $i < 2; $i++) {
            WorkflowEvent::create([
                'user_id'      => $this->user->id,
                'event_type'   => 'execution.abandoned',
                'subject_type' => 'execution',
                'subject_id'   => 700 + $i,
                'context'      => [],
                'session_hash' => str_repeat('a', 64),
                'happened_at'  => now()->subDays($i + 1),
            ]);
        }

        $exit = Artisan::call('analytics:report', [
            '--user'   => $this->user->id,
            '--type'   => 'workflow-friction',
            '--period' => 'last-30-days',
        ]);

        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Abandoned workflows', $output);
    }

    public function test_strategy_evolution_runs_with_strategy_option(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->closedExecution(now()->subDays($i + 1)->format('Y-m-d H:i:s'), pnl: '100');
        }

        $exit = Artisan::call('analytics:report', [
            '--user'     => $this->user->id,
            '--type'     => 'strategy-evolution',
            '--period'   => 'last-30-days',
            '--strategy' => $this->version->strategy_id,
        ]);

        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Strategy: Breakout', $output);
        $this->assertStringContainsString('v1', $output);
    }

    public function test_unknown_type_fails(): void
    {
        $exit = Artisan::call('analytics:report', [
            '--user' => $this->user->id,
            '--type' => 'bogus',
        ]);
        $this->assertSame(2, $exit);
        $this->assertStringContainsString('Unknown --type value', Artisan::output());
    }

    private function closedExecution(string $closedAt, string $pnl): StrategyExecution
    {
        $closed = CarbonImmutable::parse($closedAt, 'UTC');

        return StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => $pnl,
            'realized_r'          => '1.0',
            'planned_at'          => $closed->subHours(2),
            'opened_at'           => $closed->subHour(),
            'closed_at'           => $closed,
        ]);
    }
}
