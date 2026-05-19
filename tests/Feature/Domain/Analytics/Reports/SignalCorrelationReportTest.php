<?php

namespace Tests\Feature\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Metrics\CohortAnalyzer;
use App\Domain\Analytics\Queries\ClosedExecutionsInPeriod;
use App\Domain\Analytics\Reports\SignalCorrelationReport;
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
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignalCorrelationReportTest extends TestCase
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

    public function test_no_signals_means_zero_rows(): void
    {
        // 4 executions in period, no signals attached anywhere.
        for ($i = 0; $i < 4; $i++) {
            $this->closedExecution('2026-05-'.(10 + $i).' 10:00:00', pnl: '50');
        }

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $this->assertSame(4, $report->sampleSize);
        $this->assertSame([], $report->rows);
    }

    public function test_cohort_split_uses_only_active_signals_and_computes_correct_metrics(): void
    {
        // 6 executions with active AveragedLoser signal — all losers (-100)
        for ($i = 0; $i < 6; $i++) {
            $e = $this->closedExecution('2026-05-'.(10 + $i).' 10:00:00', pnl: '-100');
            $this->attachSignal($e, BehavioralSignalType::AveragedLoser, BehavioralSignalStatus::Detected);
        }
        // 2 executions with a REJECTED AveragedLoser signal — should NOT count as matching
        for ($i = 0; $i < 2; $i++) {
            $e = $this->closedExecution('2026-05-'.(20 + $i).' 10:00:00', pnl: '100');
            $this->attachSignal($e, BehavioralSignalType::AveragedLoser, BehavioralSignalStatus::Rejected);
        }
        // 4 executions with no signals — winners (+200)
        for ($i = 0; $i < 4; $i++) {
            $this->closedExecution('2026-05-'.(23 + $i).' 10:00:00', pnl: '200');
        }

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $this->assertSame(12, $report->sampleSize);
        $this->assertCount(1, $report->rows, 'only AveragedLoser type is present in active form');

        $row = $report->row(BehavioralSignalType::AveragedLoser);
        $this->assertNotNull($row);

        // Cohort sizes — 6 active matching, 6 complement (2 rejected + 4 no signal)
        $this->assertSame(6, $row->cohort->matching->sampleSize);
        $this->assertSame(6, $row->cohort->complement->sampleSize);

        // Matching: 6 losers @ -100 → expectancy -100, win rate 0/6 = 0.0000
        $this->assertSame('-100.00', $row->cohort->matching->metric(MetricKey::Expectancy)->value);
        $this->assertSame('0.0000',  $row->cohort->matching->metric(MetricKey::WinRate)->value);

        // Complement: 2×100 + 4×200 = 1000 / 6 = 166.66 (bcmath truncates at 2 dp)
        $this->assertSame('166.66', $row->cohort->complement->metric(MetricKey::Expectancy)->value);
        $this->assertSame('1.0000', $row->cohort->complement->metric(MetricKey::WinRate)->value);

        // Both sides ≥ 3 → sufficientSample TRUE
        $this->assertTrue($row->sufficientSample);
    }

    public function test_row_with_tiny_cohort_is_flagged_insufficient_sample(): void
    {
        // 2 executions with ScaledWinner, 10 without — matching cohort is below threshold (3)
        for ($i = 0; $i < 2; $i++) {
            $e = $this->closedExecution('2026-05-'.(10 + $i).' 10:00:00', pnl: '500');
            $this->attachSignal($e, BehavioralSignalType::ScaledWinner);
        }
        for ($i = 0; $i < 10; $i++) {
            $this->closedExecution('2026-05-'.(12 + $i).' 10:00:00', pnl: '50');
        }

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $row = $report->row(BehavioralSignalType::ScaledWinner);
        $this->assertNotNull($row);
        $this->assertSame(2,  $row->cohort->matching->sampleSize);
        $this->assertSame(10, $row->cohort->complement->sampleSize);
        $this->assertFalse($row->sufficientSample, 'matching cohort 2 < threshold 3 → insufficient');

        // Threshold is exposed on the result for renderers to explain why
        $this->assertSame(SignalCorrelationReport::MIN_SAMPLE_SIZE, $report->minSampleSize);
    }

    public function test_sufficient_rows_helper_filters_correctly(): void
    {
        // 6 with AveragedLoser (sufficient), 2 with ScaledWinner (insufficient)
        for ($i = 0; $i < 6; $i++) {
            $e = $this->closedExecution('2026-05-'.(10 + $i).' 10:00:00', pnl: '-100');
            $this->attachSignal($e, BehavioralSignalType::AveragedLoser);
        }
        for ($i = 0; $i < 2; $i++) {
            $e = $this->closedExecution('2026-05-'.(16 + $i).' 10:00:00', pnl: '500');
            $this->attachSignal($e, BehavioralSignalType::ScaledWinner);
        }
        // Add 6 more "no signal" executions to give AveragedLoser a sufficient complement
        for ($i = 0; $i < 6; $i++) {
            $this->closedExecution('2026-05-'.(18 + $i).' 10:00:00', pnl: '100');
        }

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $this->assertCount(2, $report->rows);
        $sufficient = $report->sufficientRows();
        $this->assertCount(1, $sufficient);
        $this->assertSame(BehavioralSignalType::AveragedLoser, $sufficient[0]->signalType);
    }

    public function test_rows_are_ordered_by_behavioral_signal_type_case_order(): void
    {
        // Attach signals in a deliberately scrambled order; result rows
        // should still follow BehavioralSignalType::cases() order.
        $e1 = $this->closedExecution('2026-05-10 10:00:00', pnl: '100');
        $this->attachSignal($e1, BehavioralSignalType::Fear);

        $e2 = $this->closedExecution('2026-05-11 10:00:00', pnl: '-50');
        $this->attachSignal($e2, BehavioralSignalType::OversizedPosition);

        $e3 = $this->closedExecution('2026-05-12 10:00:00', pnl: '20');
        $this->attachSignal($e3, BehavioralSignalType::PartialProfitTaken);

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        // Per enum: PartialProfitTaken (#1), OversizedPosition (#2), Fear (#10)
        $orderedTypes = array_map(fn ($r) => $r->signalType, $report->rows);
        $this->assertSame(
            [
                BehavioralSignalType::PartialProfitTaken,
                BehavioralSignalType::OversizedPosition,
                BehavioralSignalType::Fear,
            ],
            $orderedTypes,
        );
    }

    public function test_descriptions_are_descriptive_not_causal(): void
    {
        // Seed something so we get a row
        $e = $this->closedExecution('2026-05-10 10:00:00', pnl: '-100');
        $this->attachSignal($e, BehavioralSignalType::AveragedLoser);

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $row = $report->row(BehavioralSignalType::AveragedLoser);
        $this->assertNotNull($row);

        // Canonical descriptive phrasing
        $this->assertStringContainsString('compared to those without', $row->description);

        // Forbidden causal/interpretive vocabulary — must never appear in
        // descriptions of cohort comparisons. Catches drift forever.
        $forbidden = [
            'causes', 'caused', 'because', 'leads to', 'results in',
            'proves', 'shows that', 'significant', 'significantly',
            'bad', 'good', 'should', 'avoid', 'always', 'never',
        ];
        foreach ($report->rows as $r) {
            foreach ($forbidden as $word) {
                $this->assertStringNotContainsStringIgnoringCase(
                    $word,
                    $r->description,
                    "Row {$r->signalType->value} description must stay non-causal — '{$word}' is interpretive/causal language.",
                );
            }
        }
    }

    /** Helpers ----------------------------------------------- */

    private function makeReport(): SignalCorrelationReport
    {
        return new SignalCorrelationReport(new ClosedExecutionsInPeriod, new CohortAnalyzer);
    }

    private function closedExecution(string $closedAt, string $pnl = '100'): StrategyExecution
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
            'realized_r'          => bccomp($pnl, '0', 8) >= 0 ? '1.0' : '-1.0',
            'planned_at'          => $closed->subHours(2),
            'opened_at'           => $closed->subHour(),
            'closed_at'           => $closed,
        ]);
    }

    private function attachSignal(
        StrategyExecution $exec,
        BehavioralSignalType $type,
        BehavioralSignalStatus $status = BehavioralSignalStatus::Detected,
    ): BehavioralSignal {
        return BehavioralSignal::create([
            'user_id'               => $this->user->id,
            'strategy_execution_id' => $exec->id,
            'strategy_version_id'   => $exec->strategy_version_id,
            'type'                  => $type->value,
            'tier'                  => BehavioralSignalTier::Mechanical->value,
            'category'              => BehavioralSignalCategory::PositionManagement->value,
            'source'                => BehavioralSignalSource::TradeLegs->value,
            'detection_mode'        => BehavioralSignalDetectionMode::Automatic->value,
            'status'                => $status->value,
            'confidence'            => '0.90',
            'severity'              => BehavioralSignalSeverity::High->value,
            'evidence'              => [],
            'detected_at'           => $exec->closed_at,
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
