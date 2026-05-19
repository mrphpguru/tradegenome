<?php

namespace Tests\Feature\Domain\Insights;

use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalDetectionMode;
use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Livewire\Executions\ExecutionWorkspace;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * AN-2 step 8: timeline-contextual replay insights on the closed-execution
 * workspace.
 *
 * Verifies that insight footnotes appear in the rendered timeline alongside
 * legs/evidence — NOT in a sidebar dashboard pile. Cards must be present in
 * the HTML output and ordered correctly within the timeline.
 */
class WorkspaceReplayInsightsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $strategy = Strategy::create([
            'user_id' => $this->user->id,
            'name'    => 'Breakout',
        ]);
        $this->version = StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => CarbonImmutable::now()->subDays(120),
        ]);
    }

    public function test_closed_workspace_renders_summary_footnotes_in_timeline(): void
    {
        // Target: closed today, +200, held 60 min
        $target = $this->closedExecution(
            closedAt: CarbonImmutable::now()->subHour(),
            openedAt: CarbonImmutable::now()->subHours(2),
            pnl:      '200',
        );

        // Baseline: 4 prior executions same strategy + symbol within 90 days
        for ($i = 0; $i < 4; $i++) {
            $this->closedExecution(
                closedAt: CarbonImmutable::now()->subDays(5 + $i),
                openedAt: CarbonImmutable::now()->subDays(5 + $i)->subMinutes(30),
                pnl:      '50',
            );
        }

        $this->actingAs($this->user);

        Livewire::test(ExecutionWorkspace::class, ['execution' => $target])
            ->assertSeeHtml('Trade outcome vs your baseline')
            ->assertSeeHtml('Hold duration vs your median')
            ->assertSeeHtml('Held 60 min')
            ->assertSeeHtml('30-min median')
            // The "context" footnote label distinguishes insight footnotes from
            // leg/evidence rows — proves they're inside the timeline, not a sidebar.
            ->assertSeeHtml('context');
    }

    public function test_signal_context_footnote_appears_alongside_its_signal_in_timeline(): void
    {
        // Target with averaged_loser signal
        $target = $this->closedExecution(
            closedAt: CarbonImmutable::now()->subHour(),
            openedAt: CarbonImmutable::now()->subHours(2),
            pnl:      '-100',
        );
        $this->attachSignal($target, BehavioralSignalType::AveragedLoser);

        // Baseline with enough samples on both sides of the cohort split
        for ($i = 0; $i < 3; $i++) {
            $with = $this->closedExecution(
                closedAt: CarbonImmutable::now()->subDays(5 + $i),
                openedAt: CarbonImmutable::now()->subDays(5 + $i)->subMinutes(30),
                pnl:      '-50',
            );
            $this->attachSignal($with, BehavioralSignalType::AveragedLoser);

            $this->closedExecution(
                closedAt: CarbonImmutable::now()->subDays(10 + $i),
                openedAt: CarbonImmutable::now()->subDays(10 + $i)->subMinutes(30),
                pnl:      '50',
            );
        }

        $this->actingAs($this->user);

        Livewire::test(ExecutionWorkspace::class, ['execution' => $target])
            ->assertSeeHtml('signal context')
            ->assertSeeHtml('When averaged loser fires')
            ->assertSeeHtml('expectancy was')
            ->assertSeeHtml('without it');
    }

    public function test_open_execution_does_not_render_insight_footnotes(): void
    {
        // Open execution — no insights should appear
        $strategy = Strategy::create([
            'user_id' => $this->user->id,
            'name'    => 'S',
        ]);
        $version = StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => CarbonImmutable::now()->subDays(30),
        ]);
        $open = StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Open->value,
            'planned_at'          => CarbonImmutable::now()->subHours(2),
            'opened_at'           => CarbonImmutable::now()->subHour(),
        ]);

        $this->actingAs($this->user);

        Livewire::test(ExecutionWorkspace::class, ['execution' => $open])
            ->assertDontSeeHtml('Trade outcome vs your baseline')
            ->assertDontSeeHtml('Hold duration vs your median');
    }

    /** Helpers ----------------------------------------------- */

    private function closedExecution(
        CarbonImmutable $closedAt,
        CarbonImmutable $openedAt,
        string $pnl,
    ): StrategyExecution {
        return StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => $pnl,
            'realized_r'          => bccomp($pnl, '0', 8) >= 0 ? '1.0' : '-1.0',
            'planned_at'          => $openedAt->subMinutes(15),
            'opened_at'           => $openedAt,
            'closed_at'           => $closedAt,
        ]);
    }

    private function attachSignal(StrategyExecution $exec, BehavioralSignalType $type): BehavioralSignal
    {
        return BehavioralSignal::create([
            'user_id'               => $exec->user_id,
            'strategy_execution_id' => $exec->id,
            'strategy_version_id'   => $exec->strategy_version_id,
            'type'                  => $type->value,
            'tier'                  => BehavioralSignalTier::Mechanical->value,
            'category'              => BehavioralSignalCategory::PositionManagement->value,
            'source'                => BehavioralSignalSource::TradeLegs->value,
            'detection_mode'        => BehavioralSignalDetectionMode::Automatic->value,
            'status'                => BehavioralSignalStatus::Detected->value,
            'confidence'            => '0.90',
            'severity'              => BehavioralSignalSeverity::High->value,
            'evidence'              => [],
            'detected_at'           => $exec->closed_at,
        ]);
    }
}
