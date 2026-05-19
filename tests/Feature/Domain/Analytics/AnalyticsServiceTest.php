<?php

namespace Tests\Feature\Domain\Analytics;

use App\Domain\Analytics\DTOs\CognitionMismatchReportResult;
use App\Domain\Analytics\DTOs\ExecutionBehaviorReportResult;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\DTOs\SignalCorrelationReportResult;
use App\Domain\Analytics\DTOs\StrategyEvolutionReportResult;
use App\Domain\Analytics\DTOs\WorkflowFrictionReportResult;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Smoke test that the facade resolves through the container and returns
 * the right typed result for each report. The contracts of the reports
 * themselves are covered by per-report test files.
 */
class AnalyticsServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_facade_method_returns_the_correct_result_type(): void
    {
        $user = User::factory()->create();

        $strategy = Strategy::create(['user_id' => $user->id, 'name' => 'S']);
        StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);

        $service = app(AnalyticsService::class);

        $period = new Period(
            start:       CarbonImmutable::parse('2026-05-01 00:00:00', 'Asia/Kolkata'),
            end:         CarbonImmutable::parse('2026-06-01 00:00:00', 'Asia/Kolkata'),
            granularity: PeriodGranularity::Month,
            label:       'May 2026',
        );

        $this->assertInstanceOf(
            ExecutionBehaviorReportResult::class,
            $service->executionBehavior($period, new Scope($user->id)),
        );

        $this->assertInstanceOf(
            SignalCorrelationReportResult::class,
            $service->signalCorrelation($period, new Scope($user->id)),
        );

        $this->assertInstanceOf(
            CognitionMismatchReportResult::class,
            $service->cognitionMismatch($period, new Scope($user->id)),
        );

        $this->assertInstanceOf(
            StrategyEvolutionReportResult::class,
            $service->strategyEvolution($period, new Scope($user->id, strategyId: $strategy->id)),
        );

        $this->assertInstanceOf(
            WorkflowFrictionReportResult::class,
            $service->workflowFriction($period, new Scope($user->id)),
        );
    }
}
