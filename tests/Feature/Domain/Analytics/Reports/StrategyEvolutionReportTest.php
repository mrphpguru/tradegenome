<?php

namespace Tests\Feature\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Queries\ClosedExecutionsInPeriod;
use App\Domain\Analytics\Reports\StrategyEvolutionReport;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class StrategyEvolutionReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Strategy $strategy;
    private StrategyVersion $v1;
    private StrategyVersion $v2;
    private Period $may2026Period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->strategy = Strategy::create([
            'user_id' => $this->user->id,
            'name'    => 'Breakout v.X',
        ]);
        $this->v1 = StrategyVersion::create([
            'strategy_id'    => $this->strategy->id,
            'version_number' => 1,
            'is_active'      => false,
            'effective_from' => CarbonImmutable::parse('2026-04-01 00:00:00'),
        ]);
        $this->v2 = StrategyVersion::create([
            'strategy_id'    => $this->strategy->id,
            'version_number' => 2,
            'is_active'      => true,
            'effective_from' => CarbonImmutable::parse('2026-05-01 00:00:00'),
        ]);
        $this->may2026Period = new Period(
            start:       CarbonImmutable::parse('2026-05-01 00:00:00', 'Asia/Kolkata'),
            end:         CarbonImmutable::parse('2026-06-01 00:00:00', 'Asia/Kolkata'),
            granularity: PeriodGranularity::Month,
            label:       'May 2026',
        );
    }

    public function test_requires_strategy_id_in_scope(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('strategyId');

        $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));
    }

    public function test_unknown_strategy_id_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not found');

        $this->makeReport()->build(
            $this->may2026Period,
            new Scope(userId: $this->user->id, strategyId: 99999),
        );
    }

    public function test_one_row_per_version_with_correct_metrics_and_delta(): void
    {
        // v1: 4 executions in May, 3 winners @ +100 and 1 loser @ -50 → expectancy 62.50
        for ($i = 0; $i < 3; $i++) {
            $this->closedExecution($this->v1, '2026-05-'.(10 + $i).' 10:00:00', pnl: '100');
        }
        $this->closedExecution($this->v1, '2026-05-13 10:00:00', pnl: '-50');

        // v2: 4 executions in May, 4 winners @ +200 → expectancy 200.00
        for ($i = 0; $i < 4; $i++) {
            $this->closedExecution($this->v2, '2026-05-'.(20 + $i).' 10:00:00', pnl: '200');
        }

        $report = $this->makeReport()->build(
            $this->may2026Period,
            new Scope(userId: $this->user->id, strategyId: $this->strategy->id),
        );

        $this->assertSame('Breakout v.X', $report->strategyName);
        $this->assertSame(8, $report->sampleSize);
        $this->assertCount(2, $report->rows, 'one row per version with period activity');

        // Rows ordered by version_number ascending
        $row1 = $report->rows[0];
        $row2 = $report->rows[1];
        $this->assertSame(1, $row1->versionNumber);
        $this->assertSame(2, $row2->versionNumber);

        // Per-version metric values
        $this->assertSame('62.50',  $row1->metric(MetricKey::Expectancy)->value);
        $this->assertSame('200.00', $row2->metric(MetricKey::Expectancy)->value);
        $this->assertSame(4, $row1->sampleSize);
        $this->assertSame(4, $row2->sampleSize);

        // v1 has no prior → no delta
        $this->assertNull($row1->deltaVsPrior);

        // v2 delta vs v1: expectancy 200 - 62.5 = 137.5
        $this->assertNotNull($row2->deltaVsPrior);
        $this->assertSame('137.5000', $row2->delta(MetricKey::Expectancy)->value);
        // Delta sample size = min of contributing cohorts
        $this->assertSame(4, $row2->delta(MetricKey::Expectancy)->sampleSize);
        // Delta inherits unit
        $this->assertSame('inr', $row2->delta(MetricKey::Expectancy)->unit);
    }

    public function test_versions_with_no_period_executions_are_omitted(): void
    {
        // v1 has no May executions; v2 has 3
        for ($i = 0; $i < 3; $i++) {
            $this->closedExecution($this->v2, '2026-05-'.(10 + $i).' 10:00:00', pnl: '100');
        }

        $report = $this->makeReport()->build(
            $this->may2026Period,
            new Scope(userId: $this->user->id, strategyId: $this->strategy->id),
        );

        // Only v2 has activity → 1 row, no delta (it's the first row shown).
        $this->assertCount(1, $report->rows);
        $this->assertSame(2, $report->rows[0]->versionNumber);
        $this->assertNull($report->rows[0]->deltaVsPrior);
    }

    public function test_scopes_to_specified_strategy_only(): void
    {
        // Build another strategy with its own versions and executions in May.
        $otherStrategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'Other']);
        $otherVersion = StrategyVersion::create([
            'strategy_id'    => $otherStrategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => CarbonImmutable::parse('2026-04-01 00:00:00'),
        ]);
        for ($i = 0; $i < 5; $i++) {
            $this->closedExecution($otherVersion, '2026-05-'.(10 + $i).' 10:00:00', pnl: '500');
        }

        // The target strategy gets only 2 executions on v2.
        $this->closedExecution($this->v2, '2026-05-20 10:00:00', pnl: '100');
        $this->closedExecution($this->v2, '2026-05-21 10:00:00', pnl: '100');

        $report = $this->makeReport()->build(
            $this->may2026Period,
            new Scope(userId: $this->user->id, strategyId: $this->strategy->id),
        );

        $this->assertSame(2, $report->sampleSize, 'other strategy excluded');
        $this->assertCount(1, $report->rows);
        $this->assertSame('Breakout v.X', $report->strategyName);
    }

    /** Helpers ----------------------------------------------- */

    private function makeReport(): StrategyEvolutionReport
    {
        return new StrategyEvolutionReport(new ClosedExecutionsInPeriod);
    }

    private function closedExecution(
        StrategyVersion $version,
        string $closedAt,
        string $pnl,
    ): StrategyExecution {
        $closed = CarbonImmutable::parse($closedAt, 'UTC');

        return StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => $pnl,
            'realized_r'          => bccomp($pnl, '0', 8) >= 0 ? '1.0' : '-1.0',
            'planned_at'          => $closed->subHours(2),
            'opened_at'           => $closed->subHour(),
            'closed_at'           => $closed,
        ]);
    }
}
