<?php

namespace Tests\Feature\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Queries\ClosedExecutionsInPeriod;
use App\Domain\Analytics\Reports\ExecutionBehaviorReport;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * End-to-end fixture-trader test for the first report in the pipeline.
 *
 * Also includes the replay-invariance check from docs/ANALYTICS_FOUNDATION.md
 * §13 ring 5: mutate a leg, re-build the report, assert dataAsOf changed
 * and the affected metric updated as predicted. Catches the entire class
 * of "did we accidentally cache something" bugs.
 */
class ExecutionBehaviorReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;
    private Period $may2026Period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->version = $this->makeStrategyVersion($this->user);

        $this->may2026Period = new Period(
            start:       CarbonImmutable::parse('2026-05-01 00:00:00', 'Asia/Kolkata'),
            end:         CarbonImmutable::parse('2026-06-01 00:00:00', 'Asia/Kolkata'),
            granularity: PeriodGranularity::Month,
            label:       'May 2026',
        );
    }

    public function test_report_builds_descriptive_metrics_for_fixture_trader(): void
    {
        $this->seedFixtureTrader();

        $report = $this->makeReport()->build(
            $this->may2026Period,
            new Scope($this->user->id),
        );

        $this->assertSame(4, $report->sampleSize);

        // Trade count
        $this->assertSame('4', $report->row(MetricKey::TradeCount)->value->value);

        // Scale-in: only Exec B has a scale-in leg → 1/4 = 0.25
        $this->assertSame('0.25', $report->row(MetricKey::ScaleInFrequency)->value->value);

        // Partial exit: only Exec C → 0.25
        $this->assertSame('0.25', $report->row(MetricKey::PartialExitFrequency)->value->value);

        // Stop hit: only Exec D → 0.25
        $this->assertSame('0.25', $report->row(MetricKey::StopHitFrequency)->value->value);

        // Target hit: none → 0.00
        $this->assertSame('0.00', $report->row(MetricKey::TargetHitFrequency)->value->value);

        // Hedge usage: C and D share a group, both in result set → 2/4 = 0.5000
        $this->assertSame('0.5000', $report->row(MetricKey::HedgeUsageFrequency)->value->value);

        // Average hold: (30 + 60 + 90 + 30) / 4 = 52.5 minutes
        $this->assertSame('52.5', $report->row(MetricKey::AverageHoldMinutes)->value->value);
    }

    public function test_report_descriptions_are_descriptive_not_interpretive(): void
    {
        $this->seedFixtureTrader();

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        // Spot-check the language. The descriptions must answer "what does
        // this measure?" not "what does it imply?".
        $scaleIn = $report->row(MetricKey::ScaleInFrequency);
        $this->assertStringContainsString('per closed execution', $scaleIn->description);

        // Smoke-test against interpretive vocabulary that should NEVER
        // leak into descriptions of category-1 metrics.
        foreach ($report->rows as $row) {
            $forbidden = ['aggressive', 'reckless', 'disciplined', 'emotional', 'overtraded', 'should'];
            foreach ($forbidden as $word) {
                $this->assertStringNotContainsStringIgnoringCase(
                    $word,
                    (string) $row->description,
                    "Row {$row->key->value} description must stay descriptive — '{$word}' is interpretive language.",
                );
            }
        }
    }

    public function test_excludes_executions_outside_period_and_other_users(): void
    {
        $this->seedFixtureTrader();

        // Another user's trade fully inside May should not appear.
        $other = User::factory()->create();
        $otherVersion = $this->makeStrategyVersion($other);
        $this->closedExecution($other, $otherVersion, '2026-05-15 10:00:00');

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        // Still 4 (just the in-period current-user executions).
        $this->assertSame(4, $report->sampleSize);
    }

    public function test_replay_invariance_mutating_a_leg_updates_metrics_and_data_as_of(): void
    {
        $this->seedFixtureTrader();

        $report1 = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));
        $initialScaleIn = $report1->row(MetricKey::ScaleInFrequency)->value->value;
        $initialDataAsOf = $report1->dataAsOf;
        $this->assertSame('0.25', $initialScaleIn);

        // Mutate: add a scale-in leg to Exec A. Force updated_at to a
        // known future instant so dataAsOf demonstrably advances even
        // when both report builds happen inside the same wall-clock
        // second (Eloquent timestamps are second-precision).
        $execA = StrategyExecution::query()->where('symbol', 'NIFTY')->firstOrFail();
        TradeLeg::create([
            'strategy_execution_id' => $execA->id,
            'kind'                  => LegKind::ScaleIn->value,
            'side'                  => 'buy',
            'quantity'              => '10',
            'price'                 => '24050',
            'executed_at'           => CarbonImmutable::parse('2026-05-10 09:30:00'),
        ]);
        $execA->forceFill([
            'updated_at' => $initialDataAsOf->addMinute(),
        ])->save();

        // Re-build the report from raw rows. No caching → must reflect.
        $report2 = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        // Affected metric: scale_in_frequency now 2/4 = 0.50
        $this->assertSame('0.50', $report2->row(MetricKey::ScaleInFrequency)->value->value);
        // Unrelated metrics unchanged
        $this->assertSame('0.25', $report2->row(MetricKey::PartialExitFrequency)->value->value);
        // dataAsOf advanced
        $this->assertTrue(
            $report2->dataAsOf->gt($initialDataAsOf),
            "dataAsOf should have advanced after mutation",
        );
    }

    /** Fixtures ----------------------------------------------- */

    private function seedFixtureTrader(): void
    {
        // Exec A — entry + exit only. 30 min hold.
        $a = $this->closedExecution($this->user, $this->version, '2026-05-10 09:45:00',
            symbol: 'NIFTY', openedAt: '2026-05-10 09:15:00');
        $this->leg($a, LegKind::Entry, 'buy',  '2026-05-10 09:15:00');
        $this->leg($a, LegKind::Exit,  'sell', '2026-05-10 09:45:00');

        // Exec B — entry + scale-in + exit. 60 min hold.
        $b = $this->closedExecution($this->user, $this->version, '2026-05-11 11:00:00',
            symbol: 'NIFTY', openedAt: '2026-05-11 10:00:00');
        $this->leg($b, LegKind::Entry,   'buy',  '2026-05-11 10:00:00');
        $this->leg($b, LegKind::ScaleIn, 'buy',  '2026-05-11 10:30:00');
        $this->leg($b, LegKind::Exit,    'sell', '2026-05-11 11:00:00');

        // Group used for hedging (C + D share it).
        $group = ExecutionGroup::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'label'               => 'NIFTY + CRUDEOIL hedge',
            'decided_at'          => CarbonImmutable::parse('2026-05-12 11:00:00'),
        ]);

        // Exec C — entry + partial-exit + exit, in hedge group. 90 min hold.
        $c = $this->closedExecution($this->user, $this->version, '2026-05-12 13:00:00',
            symbol: 'NIFTY', openedAt: '2026-05-12 11:30:00', groupId: $group->id);
        $this->leg($c, LegKind::Entry,       'buy',  '2026-05-12 11:30:00');
        $this->leg($c, LegKind::PartialExit, 'sell', '2026-05-12 12:30:00');
        $this->leg($c, LegKind::Exit,        'sell', '2026-05-12 13:00:00');

        // Exec D — entry + stop, in same hedge group as C. 30 min hold.
        $d = $this->closedExecution($this->user, $this->version, '2026-05-12 12:30:00',
            symbol: 'CRUDEOIL', openedAt: '2026-05-12 12:00:00', groupId: $group->id);
        $this->leg($d, LegKind::Entry, 'sell', '2026-05-12 12:00:00');
        $this->leg($d, LegKind::Stop,  'buy',  '2026-05-12 12:30:00');

        // Out-of-period (April): should be excluded by period scoping.
        $this->closedExecution($this->user, $this->version, '2026-04-25 15:00:00');
    }

    private function makeReport(): ExecutionBehaviorReport
    {
        return new ExecutionBehaviorReport(new ClosedExecutionsInPeriod);
    }

    private function closedExecution(
        User $user,
        StrategyVersion $version,
        string $closedAt,
        string $symbol = 'NIFTY',
        ?string $openedAt = null,
        ?int $groupId = null,
    ): StrategyExecution {
        $closed = CarbonImmutable::parse($closedAt, 'UTC');
        $opened = $openedAt !== null ? CarbonImmutable::parse($openedAt, 'UTC') : $closed->subHour();

        return StrategyExecution::create([
            'user_id'             => $user->id,
            'strategy_version_id' => $version->id,
            'execution_group_id'  => $groupId,
            'symbol'              => $symbol,
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => '100',
            'realized_r'          => '1.0',
            'planned_at'          => $opened->subMinutes(15),
            'opened_at'           => $opened,
            'closed_at'           => $closed,
        ]);
    }

    private function leg(StrategyExecution $exec, LegKind $kind, string $side, string $executedAt): TradeLeg
    {
        return TradeLeg::create([
            'strategy_execution_id' => $exec->id,
            'kind'                  => $kind->value,
            'side'                  => $side,
            'quantity'              => '10',
            'price'                 => '24000',
            'executed_at'           => CarbonImmutable::parse($executedAt, 'UTC'),
        ]);
    }

    private function makeStrategyVersion(User $user): StrategyVersion
    {
        $strategy = Strategy::create(['user_id' => $user->id, 'name' => 'S']);

        return StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);
    }
}
