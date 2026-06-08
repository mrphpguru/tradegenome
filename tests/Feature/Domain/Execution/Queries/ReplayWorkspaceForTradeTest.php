<?php

namespace Tests\Feature\Domain\Execution\Queries;

use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalDetectionMode;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Evidence\Enums\EvidenceCategory;
use App\Domain\Evidence\Models\ExecutionEvidence;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Execution\Queries\ReplayWorkspaceForTrade;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Preparation\Models\DailyPreparation;
use App\Domain\Preparation\Models\TradePlan;
use App\Domain\Preparation\Models\TradePlanScenario;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReplayWorkspaceForTradeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;
    private string $tz = 'Asia/Kolkata';

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['timezone' => $this->tz]);
        $this->version = $this->makeStrategyVersion($this->user);
    }

    public function test_group_card_loads_the_full_trade_idea_across_days(): void
    {
        $group = ExecutionGroup::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'label'               => 'Long Synthetic NIFTY',
            'decided_at'          => $this->local('2026-05-10 09:00:00'),
        ]);

        $first = $this->closedExecution('2026-05-10 10:00:00', '125', 'NIFTY CE', $group->id);
        $second = $this->closedExecution('2026-05-11 10:00:00', '-25', 'NIFTY PE', $group->id);
        $this->leg($first, LegKind::Entry, LegSide::Buy, '2026-05-10 09:20:00');
        $this->leg($second, LegKind::Exit, LegSide::Sell, '2026-05-11 10:00:00');

        $workspace = $this->query()->run('g:'.$group->id, '2026-05-10', $this->user->id, $this->tz);

        $this->assertFalse($workspace->notFound);
        $this->assertTrue($workspace->isGroup);
        $this->assertSame('Long Synthetic NIFTY', $workspace->label);
        $this->assertSame(2, $workspace->legCount);
        $this->assertSame(100.0, $workspace->totalPnl);
        $this->assertTrue($workspace->executions->contains('id', $first->id));
        $this->assertTrue($workspace->executions->contains('id', $second->id));
    }

    public function test_standalone_card_uses_the_same_read_model(): void
    {
        $execution = $this->closedExecution('2026-05-10 10:00:00', '90', 'BANKNIFTY');
        $this->leg($execution, LegKind::Entry, LegSide::Buy, '2026-05-10 09:30:00');

        $workspace = $this->query()->run('e:'.$execution->id, '2026-05-10', $this->user->id, $this->tz);

        $this->assertFalse($workspace->notFound);
        $this->assertFalse($workspace->isGroup);
        $this->assertSame('BANKNIFTY long', $workspace->label);
        $this->assertSame(1, $workspace->legCount);
        $this->assertSame('Replay Strategy', $workspace->strategyLabel);
        $this->assertSame('v1', $workspace->versionLabel);
    }

    public function test_other_users_trade_is_not_loaded(): void
    {
        $other = User::factory()->create(['timezone' => $this->tz]);
        $otherVersion = $this->makeStrategyVersion($other);
        $execution = $this->closedExecution('2026-05-10 10:00:00', '90', 'NIFTY', null, $other, $otherVersion);

        $workspace = $this->query()->run('e:'.$execution->id, '2026-05-10', $this->user->id, $this->tz);

        $this->assertTrue($workspace->notFound);
        $this->assertSame('Trade not found', $workspace->label);
        $this->assertTrue($workspace->timelineEvents->isEmpty());
    }

    public function test_timeline_events_include_fills_evidence_signal_journal_and_review_in_order(): void
    {
        $execution = $this->closedExecution('2026-05-10 10:00:00', '120', 'NIFTY');
        $entry = $this->leg($execution, LegKind::Entry, LegSide::Buy, '2026-05-10 09:20:00');
        $this->evidence($execution, $entry, '2026-05-10 09:21:00');
        $this->signal($execution, '2026-05-10 09:22:00');
        $this->journal($execution, 'Reviewed entry context', '2026-05-10 09:23:00');
        $this->review($execution, 'Kept the exit note close to the trade.');

        $workspace = $this->query()->run('e:'.$execution->id, '2026-05-10', $this->user->id, $this->tz);

        $this->assertSame(
            ['entry', 'evidence', 'signal', 'journal', 'review_submitted'],
            $workspace->timelineEvents->pluck('type')->all(),
        );
        $this->assertSame('Setup', $workspace->timelineEvents[1]->label);
        $this->assertSame('Kept the exit note close to the trade.', $workspace->latestLesson);
        $this->assertSame('Reviewed entry context', $workspace->journalPreview);
    }

    public function test_reflection_rolls_up_review_and_journal_facts(): void
    {
        $execution = $this->closedExecution('2026-05-10 10:00:00', '120', 'NIFTY');
        $this->leg($execution, LegKind::Entry, LegSide::Buy, '2026-05-10 09:20:00');
        $this->journal($execution, 'Stayed with the plan on entry.', '2026-05-10 09:23:00');
        $this->reviewWithFacts($execution, [
            'followed_plan'         => 'yes',
            'dominant_emotion'      => 'calm',
            'biggest_mistake_type'  => 'stop',
            'biggest_strength_type' => 'patience',
            'lesson_learned'        => 'Held the stop where it belonged.',
        ]);

        $reflection = $this->query()->run('e:'.$execution->id, '2026-05-10', $this->user->id, $this->tz)->reflection;

        $this->assertNotNull($reflection);
        $this->assertSame(1, $reflection->reviewedLegCount);
        $this->assertSame(0, $reflection->unreviewedLegCount);
        $this->assertSame('Held the stop where it belonged.', $reflection->latestLesson);
        $this->assertSame('Yes', $reflection->followedPlanLabel);
        $this->assertSame('Calm', $reflection->dominantEmotionLabel);
        $this->assertContains('Stop', $reflection->mistakeLabels->all());
        $this->assertContains('Patience', $reflection->strengthLabels->all());
        $this->assertContains('Stayed with the plan on entry.', $reflection->journalPreviews->all());
    }

    public function test_followed_plan_rolls_up_to_mixed_across_legs(): void
    {
        $group = ExecutionGroup::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'label'               => 'Two-leg structure',
            'decided_at'          => $this->local('2026-05-10 09:00:00'),
        ]);

        $first = $this->closedExecution('2026-05-10 10:00:00', '100', 'NIFTY CE', $group->id);
        $second = $this->closedExecution('2026-05-10 10:05:00', '-40', 'NIFTY PE', $group->id);
        $this->reviewWithFacts($first, ['followed_plan' => 'yes']);
        $this->reviewWithFacts($second, ['followed_plan' => 'no']);

        $reflection = $this->query()->run('g:'.$group->id, '2026-05-10', $this->user->id, $this->tz)->reflection;

        $this->assertSame('Mixed across legs', $reflection->followedPlanLabel);
    }

    public function test_plan_comparison_reports_planned_and_actual_figures(): void
    {
        $execution = StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => '120',
            'realized_r'          => '1.00',
            'planned_entry'       => '100',
            'planned_stop'        => '95',
            'planned_target'      => '110',
            'planned_quantity'    => '50',
            'planned_at'          => $this->local('2026-05-10 09:00:00'),
            'opened_at'           => $this->local('2026-05-10 09:20:00'),
            'closed_at'           => $this->local('2026-05-10 10:00:00'),
        ]);
        $this->leg($execution, LegKind::Entry, LegSide::Buy, '2026-05-10 09:20:00');

        $comparisons = $this->query()->run('e:'.$execution->id, '2026-05-10', $this->user->id, $this->tz)->planComparisons;

        $this->assertCount(1, $comparisons);
        $plan = $comparisons->first();
        $this->assertTrue($plan->hasPlan());
        $this->assertSame('100.00', $plan->plannedEntry);
        $this->assertSame('95.00', $plan->plannedStop);
        $this->assertSame('110.00', $plan->plannedTarget);
        $this->assertSame('50', $plan->plannedQuantity);
        $this->assertSame('100.50', $plan->actualEntry);
        $this->assertSame('50', $plan->actualQuantity);
    }

    public function test_morning_trade_plan_comparison_pairs_plan_with_outcome(): void
    {
        $prep = DailyPreparation::create([
            'user_id'         => $this->user->id,
            'prep_date'       => '2026-05-10',
            'market_bias'     => 'bullish',
            'bias_confidence' => 60,
        ]);
        $plan = TradePlan::create([
            'daily_preparation_id' => $prep->id,
            'user_id'              => $this->user->id,
            'symbol'               => 'NIFTY',
            'market'               => Market::NSE->value,
            'bias'                 => 'bullish',
            'conviction'           => 60,
        ]);
        // Two scenarios — the bullish one (entry 100) is closest to the fill.
        TradePlanScenario::create([
            'trade_plan_id' => $plan->id, 'user_id' => $this->user->id,
            'type' => 'bearish', 'entry' => '80', 'stop' => '85', 'target' => '70', 'sort_order' => 0,
        ]);
        TradePlanScenario::create([
            'trade_plan_id' => $plan->id, 'user_id' => $this->user->id,
            'type' => 'bullish', 'entry' => '100', 'stop' => '95', 'target' => '110', 'sort_order' => 1,
        ]);

        $execution = StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'trade_plan_id'       => $plan->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => '120',
            'realized_r'          => '2.00',
            'planned_at'          => $this->local('2026-05-10 09:00:00'),
            'opened_at'           => $this->local('2026-05-10 09:20:00'),
            'closed_at'           => $this->local('2026-05-10 10:00:00'),
        ]);
        $this->leg($execution, LegKind::Entry, LegSide::Buy, '2026-05-10 09:20:00');

        $tp = $this->query()->run('e:'.$execution->id, '2026-05-10', $this->user->id, $this->tz)->tradePlanComparison;

        $this->assertNotNull($tp);
        $this->assertSame('NIFTY', $tp->symbol);
        $this->assertSame('Bullish', $tp->biasLabel);
        $this->assertSame(60, $tp->conviction);
        $this->assertSame('Bullish', $tp->scenarioTypeLabel);
        $this->assertSame('100.00', $tp->plannedEntry);
        $this->assertSame('95.00', $tp->plannedStop);
        $this->assertSame('110.00', $tp->plannedTarget);
        $this->assertSame('2.00', $tp->plannedRiskReward);
        $this->assertSame('100.50', $tp->actualEntry);
        $this->assertSame('120.00', $tp->realizedPnl);
        $this->assertSame('2.00', $tp->realizedR);
    }

    public function test_no_trade_plan_comparison_when_execution_is_unlinked(): void
    {
        $execution = $this->closedExecution('2026-05-10 10:00:00', '90', 'BANKNIFTY');
        $this->leg($execution, LegKind::Entry, LegSide::Buy, '2026-05-10 09:20:00');

        $workspace = $this->query()->run('e:'.$execution->id, '2026-05-10', $this->user->id, $this->tz);

        $this->assertNull($workspace->tradePlanComparison);
    }

    public function test_review_gap_rolls_up_for_grouped_trade(): void
    {
        $group = ExecutionGroup::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'label'               => 'Two-leg structure',
            'decided_at'          => $this->local('2026-05-10 09:00:00'),
        ]);

        $reviewed = $this->closedExecution('2026-05-10 10:00:00', '100', 'NIFTY CE', $group->id);
        $this->closedExecution('2026-05-10 10:05:00', '-40', 'NIFTY PE', $group->id);
        $this->review($reviewed, 'One leg already reflected.');

        $workspace = $this->query()->run('g:'.$group->id, '2026-05-10', $this->user->id, $this->tz);

        $this->assertSame(1, $workspace->reviewedLegCount);
        $this->assertSame(1, $workspace->unreviewedLegCount);
        $this->assertTrue($workspace->hasReviewGap());
    }

    private function query(): ReplayWorkspaceForTrade
    {
        return new ReplayWorkspaceForTrade();
    }

    private function closedExecution(
        string $closedAtIst,
        string $pnl,
        string $symbol,
        ?int $groupId = null,
        ?User $user = null,
        ?StrategyVersion $version = null,
    ): StrategyExecution {
        $user ??= $this->user;
        $version ??= $this->version;
        $closed = $this->local($closedAtIst);

        return StrategyExecution::create([
            'user_id'             => $user->id,
            'strategy_version_id' => $version->id,
            'execution_group_id'  => $groupId,
            'symbol'              => $symbol,
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => $pnl,
            'realized_r'          => '1.00',
            'planned_at'          => $closed->subHour(),
            'opened_at'           => $closed->subHour(),
            'closed_at'           => $closed,
        ]);
    }

    private function leg(StrategyExecution $execution, LegKind $kind, LegSide $side, string $executedAtIst): TradeLeg
    {
        return TradeLeg::create([
            'strategy_execution_id' => $execution->id,
            'kind'                  => $kind->value,
            'side'                  => $side->value,
            'quantity'              => '50',
            'price'                 => '100.50',
            'executed_at'           => $this->local($executedAtIst),
        ]);
    }

    private function evidence(StrategyExecution $execution, TradeLeg $leg, string $capturedAtIst): ExecutionEvidence
    {
        return ExecutionEvidence::create([
            'user_id'               => $execution->user_id,
            'strategy_execution_id' => $execution->id,
            'trade_leg_id'          => $leg->id,
            'category'              => EvidenceCategory::Setup->value,
            'disk'                  => 'local',
            'path'                  => 'evidence/test.png',
            'original_name'         => 'setup.png',
            'mime_type'             => 'image/png',
            'size_bytes'            => 1000,
            'caption'               => 'Entry setup',
            'captured_at'           => $this->local($capturedAtIst),
        ]);
    }

    private function signal(StrategyExecution $execution, string $detectedAtIst): BehavioralSignal
    {
        return BehavioralSignal::create([
            'user_id'               => $execution->user_id,
            'strategy_execution_id' => $execution->id,
            'strategy_version_id'   => $execution->strategy_version_id,
            'type'                  => BehavioralSignalType::PartialProfitTaken->value,
            'tier'                  => BehavioralSignalTier::Mechanical->value,
            'category'              => BehavioralSignalCategory::PositionManagement->value,
            'source'                => BehavioralSignalSource::TradeLegs->value,
            'detection_mode'        => BehavioralSignalDetectionMode::Automatic->value,
            'status'                => BehavioralSignalStatus::Detected->value,
            'confidence'            => '0.80',
            'evidence'              => [],
            'detected_at'           => $this->local($detectedAtIst),
        ]);
    }

    private function journal(StrategyExecution $execution, string $notes, string $createdAtIst): JournalEntry
    {
        $entry = JournalEntry::create([
            'strategy_execution_id' => $execution->id,
            'execution_notes'       => $notes,
        ]);

        $entry->forceFill([
            'created_at' => $this->local($createdAtIst),
            'updated_at' => $this->local($createdAtIst),
        ])->save();

        return $entry;
    }

    private function review(StrategyExecution $execution, string $lesson): void
    {
        $review = ExecutionReview::create([
            'user_id'               => $execution->user_id,
            'strategy_execution_id' => $execution->id,
            'strategy_version_id'   => $execution->strategy_version_id,
            'status'                => 'submitted',
            'first_submitted_at'    => $execution->closed_at,
            'last_submitted_at'     => $execution->closed_at,
        ]);

        $version = ExecutionReviewVersion::create([
            'execution_review_id' => $review->id,
            'version_number'      => 1,
            'lesson_learned'      => $lesson,
            'submitted_at'        => $execution->closed_at,
        ]);

        $review->update(['current_version_id' => $version->id]);
    }

    /**
     * @param array<string, mixed> $facts
     */
    private function reviewWithFacts(StrategyExecution $execution, array $facts): void
    {
        $review = ExecutionReview::create([
            'user_id'               => $execution->user_id,
            'strategy_execution_id' => $execution->id,
            'strategy_version_id'   => $execution->strategy_version_id,
            'status'                => 'submitted',
            'first_submitted_at'    => $execution->closed_at,
            'last_submitted_at'     => $execution->closed_at,
        ]);

        $version = ExecutionReviewVersion::create(array_merge([
            'execution_review_id' => $review->id,
            'version_number'      => 1,
            'submitted_at'        => $execution->closed_at,
        ], $facts));

        $review->update(['current_version_id' => $version->id]);
    }

    private function makeStrategyVersion(User $user): StrategyVersion
    {
        $strategy = Strategy::create(['user_id' => $user->id, 'name' => 'Replay Strategy']);

        return StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);
    }

    private function local(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, $this->tz)->utc();
    }
}
