<?php

namespace App\Domain\Seeds\Scenarios;

use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalDetectionMode;
use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Journal\Enums\EmotionState;
use App\Domain\Journal\Enums\SetupType;
use App\Domain\Review\Enums\PlanAdherenceAnswer;
use App\Domain\Review\Enums\RepeatSetupAnswer;
use App\Domain\Review\Enums\ReviewEmotion;
use App\Domain\Review\Enums\ReviewMistakeType;
use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Contracts\CanonicalScenario;
use App\Domain\Seeds\Fixtures\ExecutionFixture;
use App\Domain\Seeds\Fixtures\JournalFixture;
use App\Domain\Seeds\Fixtures\LegFixture;
use App\Domain\Seeds\Fixtures\ReviewFixture;
use App\Domain\Seeds\Fixtures\SignalFixture;
use App\Domain\Seeds\Fixtures\StrategyFixture;
use App\Domain\Seeds\Fixtures\StrategyVersionFixture;
use App\Domain\Seeds\Fixtures\WorkflowEventFixture;
use App\Domain\Trades\Enums\Market;
use App\Models\User;

final class OversizedPositionScenario implements CanonicalScenario
{
    public const ID = 'oversized_position';
    public const PERSONA = 'carol';

    public function __construct(
        private readonly StrategyFixture $strategy,
        private readonly StrategyVersionFixture $version,
        private readonly ExecutionFixture $execution,
        private readonly LegFixture $leg,
        private readonly SignalFixture $signal,
        private readonly ReviewFixture $review,
        private readonly JournalFixture $journal,
        private readonly WorkflowEventFixture $workflowEvent,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function description(): string
    {
        return 'Carol opens executions 2.0x-3.0x the planned quantity. Four closed trades, each with a single entry leg whose quantity exceeds planned_quantity, producing oversized_position signals with severity high.';
    }

    public function expectedSignals(): array
    {
        return [
            ['type' => BehavioralSignalType::OversizedPosition->value, 'min_count' => 4],
        ];
    }

    public function expectedMetrics(): array
    {
        return [
            ['key' => 'closed_executions', 'approximate_value' => 4],
            ['key' => 'oversize_ratio_min', 'approximate_value' => 2.0],
        ];
    }

    public function tags(): array
    {
        return ['behavioral', 'risk_management', 'phase_an_1'];
    }

    public function build(User $user, DeterministicClock $clock): void
    {
        $strategy = $this->strategy->create(
            user: $user,
            name: 'Gold Intraday Momentum',
            scenario: self::ID,
            persona: self::PERSONA,
            description: 'Intraday momentum entries on MCX gold.',
            createdAt: $clock->daysAgo(50),
        );

        $version = $this->version->create(
            strategy: $strategy,
            versionNumber: 1,
            scenario: self::ID,
            persona: self::PERSONA,
            entryRules: 'Enter on impulse leg break of prior 30m high.',
            exitRules: 'Trail under last 15m low.',
            riskRules: 'Max position size = planned_quantity. Never exceed plan.',
            timeframe: '15m',
            markets: [Market::MCX->value],
            isActive: true,
            effectiveFrom: $clock->daysAgo(50),
        );

        $trades = [
            ['day' => 26, 'symbol' => 'GOLD24JUNFUT', 'entry' => 72400.0, 'exit' => 72510.0, 'plannedQty' => 1.0, 'actualQty' => 2.0,  'ratio' => 2.0],
            ['day' => 19, 'symbol' => 'GOLD24JUNFUT', 'entry' => 72650.0, 'exit' => 72720.0, 'plannedQty' => 1.0, 'actualQty' => 3.0,  'ratio' => 3.0],
            ['day' => 12, 'symbol' => 'GOLD24JUNFUT', 'entry' => 72880.0, 'exit' => 72780.0, 'plannedQty' => 1.0, 'actualQty' => 2.5,  'ratio' => 2.5],
            ['day' => 4,  'symbol' => 'GOLD24JUNFUT', 'entry' => 73100.0, 'exit' => 73180.0, 'plannedQty' => 1.0, 'actualQty' => 2.0,  'ratio' => 2.0],
        ];

        foreach ($trades as $ordinal => $trade) {
            $dayOffset = -$trade['day'];

            $plannedAt = $clock->sessionOpen($dayOffset)->subMinutes(15);
            $openedAt  = $clock->sessionOpen($dayOffset)->addMinutes(40);
            $exitAt    = $openedAt->addMinutes(90);
            $reviewAt  = $clock->sessionClose($dayOffset)->addHours(2);

            $pnl = round(($trade['exit'] - $trade['entry']) * $trade['actualQty'], 2);
            $riskPerUnit = max($trade['entry'] - ($trade['entry'] - 60.0), 0.01);
            $realizedR = round(($pnl / $trade['actualQty']) / $riskPerUnit, 2);

            $execution = $this->execution->create(
                user: $user,
                version: $version,
                symbol: $trade['symbol'],
                market: Market::MCX,
                direction: Direction::Long,
                plannedAt: $plannedAt,
                openedAt: $openedAt,
                closedAt: $exitAt,
                status: ExecutionStatus::Closed,
                plannedQuantity: $trade['plannedQty'],
                plannedEntry: $trade['entry'],
                plannedStop: $trade['entry'] - 60.0,
                plannedTarget: $trade['entry'] + 150.0,
                realizedPnl: $pnl,
                realizedR: $realizedR,
                scenario: self::ID,
                persona: self::PERSONA,
                payload: ['narrative_index' => $ordinal + 1, 'oversize_ratio' => $trade['ratio']],
            );

            $this->leg->create(
                execution: $execution,
                kind: LegKind::Entry,
                side: LegSide::Buy,
                quantity: $trade['actualQty'],
                price: $trade['entry'],
                executedAt: $openedAt,
                scenario: self::ID,
                persona: self::PERSONA,
                notes: "Entered {$trade['ratio']}x planned size.",
                payload: ['narrative_role' => 'oversized_entry'],
            );

            $this->leg->create(
                execution: $execution,
                kind: LegKind::Exit,
                side: LegSide::Sell,
                quantity: $trade['actualQty'],
                price: $trade['exit'],
                executedAt: $exitAt,
                scenario: self::ID,
                persona: self::PERSONA,
                payload: ['narrative_role' => 'exit'],
            );

            $severity = $trade['ratio'] >= 1.5
                ? BehavioralSignalSeverity::High
                : BehavioralSignalSeverity::Medium;

            $this->signal->create(
                execution: $execution,
                type: BehavioralSignalType::OversizedPosition,
                tier: BehavioralSignalTier::Mechanical,
                category: BehavioralSignalCategory::RiskManagement,
                source: BehavioralSignalSource::ExecutionMetrics,
                status: BehavioralSignalStatus::Detected,
                detectionMode: BehavioralSignalDetectionMode::Automatic,
                confidence: 0.99,
                detectedAt: $openedAt,
                evidence: [
                    'reason' => 'Actual opening quantity exceeded planned quantity.',
                    'planned_quantity' => sprintf('%.8f', $trade['plannedQty']),
                    'actual_quantity' => sprintf('%.8f', $trade['actualQty']),
                    'oversize_ratio' => sprintf('%.4f', $trade['ratio']),
                ],
                scenario: self::ID,
                persona: self::PERSONA,
                ordinal: $ordinal + 1,
                severity: $severity,
                ruleKey: 'mechanical.oversized_position.v1',
                ruleVersion: '1',
            );

            $this->journal->create(
                execution: $execution,
                createdAt: $exitAt->addMinutes(20),
                setupType: SetupType::Breakout,
                confidenceRating: 5,
                emotionBefore: EmotionState::Confident,
                emotionAfter: EmotionState::Anxious,
                executionNotes: "Felt the move would run; loaded {$trade['ratio']}x plan size.",
                mistakes: 'Used conviction as license to oversize.',
                lessons: 'Plan size is the contract. Conviction does not change the size rule.',
                scenario: self::ID,
                persona: self::PERSONA,
            );

            $this->review->create(
                execution: $execution,
                submittedAt: $reviewAt,
                followedPlan: PlanAdherenceAnswer::No,
                wouldRepeat: RepeatSetupAnswer::OnlyWithChanges,
                confidenceBefore: 5,
                confidenceAfter: 3,
                executionQuality: 3,
                discipline: 2,
                dominantEmotion: ReviewEmotion::Anxious,
                emotionIntensity: 4,
                mistakeType: ReviewMistakeType::Sizing,
                strengthType: null,
                biggestMistake: 'Doubled position size beyond plan.',
                lessonLearned: 'Size discipline first, then everything else.',
                scenario: self::ID,
                persona: self::PERSONA,
            );

            $this->workflowEvent->create(
                user: $user,
                eventType: 'execution.opened',
                subjectType: 'execution',
                subjectId: $execution->id,
                context: ['symbol' => $trade['symbol'], 'oversize_ratio' => $trade['ratio']],
                happenedAt: $openedAt,
                scenario: self::ID,
                persona: self::PERSONA,
                sessionOrdinal: $ordinal + 1,
            );

            $this->workflowEvent->create(
                user: $user,
                eventType: 'execution.closed',
                subjectType: 'execution',
                subjectId: $execution->id,
                context: ['symbol' => $trade['symbol'], 'realized_pnl' => $pnl],
                happenedAt: $exitAt,
                scenario: self::ID,
                persona: self::PERSONA,
                sessionOrdinal: $ordinal + 1,
            );
        }
    }
}
