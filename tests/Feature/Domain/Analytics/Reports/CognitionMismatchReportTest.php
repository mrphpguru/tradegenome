<?php

namespace Tests\Feature\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\CognitionDimension;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Metrics\CohortAnalyzer;
use App\Domain\Analytics\Queries\ClosedExecutionsInPeriod;
use App\Domain\Analytics\Reports\CognitionMismatchReport;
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
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Review\Enums\PlanAdherenceAnswer;
use App\Domain\Review\Enums\ReviewEmotion;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CognitionMismatchReportTest extends TestCase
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

    public function test_unreviewed_executions_are_excluded_from_cohorts(): void
    {
        // 3 reviewed (calm), 2 unreviewed
        for ($i = 0; $i < 3; $i++) {
            $e = $this->closedExecution('2026-05-'.(10 + $i).' 10:00:00', pnl: '100');
            $this->attachReview($e, dominantEmotion: ReviewEmotion::Calm, followedPlan: PlanAdherenceAnswer::Yes);
        }
        for ($i = 0; $i < 2; $i++) {
            $this->closedExecution('2026-05-'.(20 + $i).' 10:00:00', pnl: '50');
        }

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $this->assertSame(5, $report->sampleSize);
        $this->assertSame(3, $report->reviewedSampleSize);
        // The Calm cohort sees 3 matching / 0 complement (everyone reviewed is calm).
        $calm = $this->findRow($report->rows, CognitionDimension::DominantEmotion, 'calm');
        $this->assertNotNull($calm);
        $this->assertSame(3, $calm->cohort->matching->sampleSize);
        $this->assertSame(0, $calm->cohort->complement->sampleSize);
    }

    public function test_followed_plan_dominant_emotion_and_confidence_bucketing_with_correct_metrics(): void
    {
        $this->seedFixtureTrader();

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $this->assertSame(10, $report->sampleSize);
        $this->assertSame(9,  $report->reviewedSampleSize);

        // Plan adherence: yes
        // 5 matching reviewed (4 winners +200, 1 mismatch loser -50) → expectancy (800-50)/5 = 150
        // 4 complement reviewed (all losers -100) → expectancy -100
        $planYes = $this->findRow($report->rows, CognitionDimension::FollowedPlan, 'yes');
        $this->assertNotNull($planYes);
        $this->assertSame(5, $planYes->cohort->matching->sampleSize);
        $this->assertSame(4, $planYes->cohort->complement->sampleSize);
        $this->assertSame('150.00',  $planYes->cohort->matching->metric(MetricKey::Expectancy)->value);
        $this->assertSame('-100.00', $planYes->cohort->complement->metric(MetricKey::Expectancy)->value);
        $this->assertTrue($planYes->sufficientSample);

        // Plan adherence: no — mirror of above (4 matching, 5 complement)
        $planNo = $this->findRow($report->rows, CognitionDimension::FollowedPlan, 'no');
        $this->assertNotNull($planNo);
        $this->assertSame(4, $planNo->cohort->matching->sampleSize);
        $this->assertSame(5, $planNo->cohort->complement->sampleSize);
        $this->assertTrue($planNo->sufficientSample);

        // Confidence: 4 (the winners) — 4 matching, 5 complement
        $conf4 = $this->findRow($report->rows, CognitionDimension::ConfidenceBefore, '4');
        $this->assertNotNull($conf4);
        $this->assertSame(4, $conf4->cohort->matching->sampleSize);
        $this->assertTrue($conf4->sufficientSample);

        // Confidence: 5 (the single mismatch case) — insufficient
        $conf5 = $this->findRow($report->rows, CognitionDimension::ConfidenceBefore, '5');
        $this->assertNotNull($conf5);
        $this->assertSame(1, $conf5->cohort->matching->sampleSize);
        $this->assertFalse($conf5->sufficientSample);
    }

    public function test_perception_mismatch_rows_are_always_present_even_when_empty(): void
    {
        // Seed only "clean" trader behavior — no mismatches at all
        for ($i = 0; $i < 5; $i++) {
            $e = $this->closedExecution('2026-05-'.(10 + $i).' 10:00:00', pnl: '100');
            $this->attachReview($e,
                followedPlan: PlanAdherenceAnswer::Yes,
                dominantEmotion: ReviewEmotion::Calm,
                confidenceBefore: 4,
                disciplineScore: 4,
            );
        }

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $mismatchRows = $report->rowsForDimension(CognitionDimension::PerceptionMismatch);
        $this->assertCount(3, $mismatchRows, 'all 3 named perception-mismatch cohorts must always appear');

        foreach ($mismatchRows as $row) {
            $this->assertSame(0, $row->cohort->matching->sampleSize,
                "mismatch '{$row->bucketKey}' should have 0 matching cases on clean fixture");
            $this->assertFalse($row->sufficientSample,
                'a 0-matching mismatch must be flagged insufficient sample');
        }
    }

    public function test_perception_mismatch_detects_confident_emotion_but_loss(): void
    {
        $this->seedFixtureTrader();

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $row = $this->findRow(
            $report->rows,
            CognitionDimension::PerceptionMismatch,
            'confident_emotion_but_loss',
        );
        $this->assertNotNull($row);
        // The fixture has exactly one such case: confidence=5, calm, lost -50
        $this->assertSame(1, $row->cohort->matching->sampleSize);
    }

    public function test_perception_mismatch_detects_followed_plan_but_averaged_loser_signal(): void
    {
        // Reviewed exec that said followed_plan=yes AND has an averaged_loser signal
        $e = $this->closedExecution('2026-05-10 10:00:00', pnl: '-50');
        $this->attachReview($e, followedPlan: PlanAdherenceAnswer::Yes, dominantEmotion: ReviewEmotion::Calm);
        $this->attachSignal($e, BehavioralSignalType::AveragedLoser);

        // Add 4 plain reviewed executions for sufficient complement
        for ($i = 0; $i < 4; $i++) {
            $other = $this->closedExecution('2026-05-'.(11 + $i).' 10:00:00', pnl: '100');
            $this->attachReview($other, followedPlan: PlanAdherenceAnswer::Yes, dominantEmotion: ReviewEmotion::Calm);
        }

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $row = $this->findRow(
            $report->rows,
            CognitionDimension::PerceptionMismatch,
            'said_followed_plan_but_averaged_loser_signal',
        );
        $this->assertNotNull($row);
        $this->assertSame(1, $row->cohort->matching->sampleSize);
    }

    public function test_descriptions_are_descriptive_not_causal(): void
    {
        $this->seedFixtureTrader();

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $forbidden = [
            'causes', 'caused', 'because', 'leads to', 'results in',
            'proves', 'shows that', 'significant', 'significantly',
            'bad', 'good', 'should', 'avoid', 'always', 'never',
            'aggressive', 'reckless', 'disciplined',
            'emotional decision', 'overtraded',
        ];
        foreach ($report->rows as $row) {
            foreach ($forbidden as $word) {
                $this->assertStringNotContainsStringIgnoringCase(
                    $word,
                    $row->description,
                    "Row {$row->dimension->value}/{$row->bucketKey} description must stay non-causal — '{$word}' is interpretive/causal language.",
                );
            }
        }
    }

    public function test_sufficient_rows_helper_filters_correctly(): void
    {
        $this->seedFixtureTrader();

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $sufficient = $report->sufficientRows();
        $allSufficient = array_filter($report->rows, fn ($r) => $r->sufficientSample);

        $this->assertSame(count($allSufficient), count($sufficient));
        foreach ($sufficient as $r) {
            $this->assertTrue($r->sufficientSample);
        }
    }

    /** Fixtures ----------------------------------------------- */

    /**
     * 10 executions in May 2026:
     *   4 reviewed: followed_plan=yes, emotion=calm,    confidence=4, +200 each
     *   4 reviewed: followed_plan=no,  emotion=anxious, confidence=2, -100 each
     *   1 reviewed: followed_plan=yes, emotion=calm,    confidence=5,  -50  (PERCEPTION MISMATCH)
     *   1 unreviewed (just closed, no review submitted)
     */
    private function seedFixtureTrader(): void
    {
        $day = 10;
        for ($i = 0; $i < 4; $i++, $day++) {
            $e = $this->closedExecution("2026-05-{$day} 10:00:00", pnl: '200');
            $this->attachReview($e,
                followedPlan: PlanAdherenceAnswer::Yes,
                dominantEmotion: ReviewEmotion::Calm,
                confidenceBefore: 4,
            );
        }
        for ($i = 0; $i < 4; $i++, $day++) {
            $e = $this->closedExecution("2026-05-{$day} 10:00:00", pnl: '-100');
            $this->attachReview($e,
                followedPlan: PlanAdherenceAnswer::No,
                dominantEmotion: ReviewEmotion::Anxious,
                confidenceBefore: 2,
            );
        }

        // Perception mismatch: said calm AND followed_plan=yes, but the trade lost
        $mismatch = $this->closedExecution("2026-05-{$day} 10:00:00", pnl: '-50');
        $this->attachReview($mismatch,
            followedPlan: PlanAdherenceAnswer::Yes,
            dominantEmotion: ReviewEmotion::Calm,
            confidenceBefore: 5,
        );
        $day++;

        // Unreviewed
        $this->closedExecution("2026-05-{$day} 10:00:00", pnl: '100');
    }

    /** Helpers ----------------------------------------------- */

    private function makeReport(): CognitionMismatchReport
    {
        return new CognitionMismatchReport(new ClosedExecutionsInPeriod, new CohortAnalyzer);
    }

    private function findRow(array $rows, CognitionDimension $dim, string $bucketKey): mixed
    {
        foreach ($rows as $r) {
            if ($r->dimension === $dim && $r->bucketKey === $bucketKey) {
                return $r;
            }
        }

        return null;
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

    private function attachReview(
        StrategyExecution $exec,
        ?PlanAdherenceAnswer $followedPlan = null,
        ?ReviewEmotion $dominantEmotion = null,
        ?int $confidenceBefore = null,
        ?int $disciplineScore = null,
    ): ExecutionReviewVersion {
        $review = ExecutionReview::create([
            'user_id'               => $exec->user_id,
            'strategy_execution_id' => $exec->id,
            'strategy_version_id'   => $exec->strategy_version_id,
            'status'                => ExecutionReviewStatus::Submitted->value,
        ]);

        $version = ExecutionReviewVersion::create([
            'execution_review_id'     => $review->id,
            'version_number'          => 1,
            'followed_plan'           => $followedPlan?->value,
            'dominant_emotion'        => $dominantEmotion?->value,
            'confidence_before_trade' => $confidenceBefore,
            'discipline_score'        => $disciplineScore,
            'submitted_at'            => CarbonImmutable::parse('2026-05-15 18:00:00'),
        ]);

        $review->forceFill(['current_version_id' => $version->id])->save();

        return $version;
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
