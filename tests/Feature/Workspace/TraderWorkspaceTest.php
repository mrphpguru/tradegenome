<?php

namespace Tests\Feature\Workspace;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Actions\CreateDraftExecutionReviewAction;
use App\Domain\Review\Actions\SubmitExecutionReviewAction;
use App\Domain\Review\DTOs\ExecutionReviewData;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TraderWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_trader_can_view_workspace_shell(): void
    {
        $user = User::factory()->create();
        $version = $this->strategyVersion($user);

        $open = $this->execution($user, $version, ExecutionStatus::Open, 'NIFTY');
        $this->leg($open, 'entry', 'buy', '100', '100.00');

        $this->execution($user, $version, ExecutionStatus::Planned, 'BANKNIFTY');

        $closedNeedsReview = $this->execution($user, $version, ExecutionStatus::Closed, 'CRUDEOIL');
        app(CreateDraftExecutionReviewAction::class)($closedNeedsReview);

        $reviewed = $this->execution($user, $version, ExecutionStatus::Closed, 'GOLD');
        app(SubmitExecutionReviewAction::class)($reviewed, new ExecutionReviewData(
            lessonLearned: 'Wait for the cleaner retest.',
            submittedAt: CarbonImmutable::parse('2026-05-10 18:00:00'),
        ));

        $response = $this->actingAs($user)->get('/admin/dashboard');

        $response
            ->assertOk()
            ->assertSee('Trader Workspace')
            ->assertSee('Active Executions')
            ->assertSee('NIFTY')
            ->assertSee('Planned Executions')
            ->assertSee('BANKNIFTY')
            ->assertSee('Needs Review')
            ->assertSee('CRUDEOIL')
            ->assertSee('Recent Lessons')
            ->assertSee('Wait for the cleaner retest.');
    }

    private function strategyVersion(User $user): StrategyVersion
    {
        $strategy = Strategy::create([
            'user_id' => $user->id,
            'name' => 'Workspace Strategy',
        ]);

        return StrategyVersion::create([
            'strategy_id' => $strategy->id,
            'version_number' => 1,
            'is_active' => true,
            'effective_from' => now(),
        ]);
    }

    private function execution(User $user, StrategyVersion $version, ExecutionStatus $status, string $symbol): StrategyExecution
    {
        return StrategyExecution::create([
            'user_id' => $user->id,
            'strategy_version_id' => $version->id,
            'symbol' => $symbol,
            'market' => Market::NSE->value,
            'direction' => Direction::Long->value,
            'status' => $status->value,
            'planned_at' => CarbonImmutable::parse('2026-05-10 09:00:00'),
            'opened_at' => $status !== ExecutionStatus::Planned ? CarbonImmutable::parse('2026-05-10 09:15:00') : null,
            'closed_at' => $status === ExecutionStatus::Closed ? CarbonImmutable::parse('2026-05-10 15:30:00') : null,
            'realized_pnl' => $status === ExecutionStatus::Closed ? '250.00000000' : null,
        ]);
    }

    private function leg(StrategyExecution $execution, string $kind, string $side, string $quantity, string $price): void
    {
        $execution->legs()->create([
            'kind' => $kind,
            'side' => $side,
            'quantity' => $quantity,
            'price' => $price,
            'fees' => '0',
            'executed_at' => CarbonImmutable::parse('2026-05-10 09:15:00'),
        ]);
    }
}
