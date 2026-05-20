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

final class AveragingLoserScenario implements CanonicalScenario
{
    public const ID = 'averaging_loser';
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
        return 'Carol repeatedly adds size into open losers. Four closed long trades, each with at least one scale-in at a worse price than the running average entry, ending with a closing exit at a loss.';
    }

    public function expectedSignals(): array
    {
        return [
            ['type' => BehavioralSignalType::AveragedLoser->value, 'min_count' => 4],
        ];
    }

    public function expectedMetrics(): array
    {
        return [
            ['key' => 'closed_executions', 'approximate_value' => 4],
            ['key' => 'losing_executions', 'approximate_value' => 4],
            ['key' => 'review_versions_with_low_discipline', 'approximate_value' => 4],
        ];
    }

    public function tags(): array
    {
        return ['behavioral', 'position_management', 'cognitive_mismatch', 'phase_an_1'];
    }

    public function build(User $user, DeterministicClock $clock): void
    {
        $strategy = $this->strategy->create(
            user: $user,
            name: 'Nifty Pullback Long',
            scenario: self::ID,
            persona: self::PERSONA,
            description: 'Trend continuation pullback entries on Nifty index futures.',
            createdAt: $clock->daysAgo(60),
        );

        $version = $this->version->create(
            strategy: $strategy,
            versionNumber: 1,
            scenario: self::ID,
            persona: self::PERSONA,
            entryRules: 'Enter long on pullback to 20EMA in uptrend.',
            exitRules: 'Exit on close below 20EMA or 1R stop.',
            riskRules: 'Max 1% per trade. No averaging into losers.',
            timeframe: '15m',
            markets: [Market::NSE->value],
            notes: 'v1 of the pullback playbook.',
            isActive: true,
            effectiveFrom: $clock->daysAgo(60),
        );

        $trades = [
            ['day' => 30, 'symbol' => 'NIFTY24MAYFUT', 'entry' => 22400.0, 'scale_in' => 22310.0, 'exit' => 22250.0, 'quantity' => 50.0],
            ['day' => 22, 'symbol' => 'NIFTY24MAYFUT', 'entry' => 22550.0, 'scale_in' => 22480.0, 'exit' => 22400.0, 'quantity' => 50.0],
            ['day' => 15, 'symbol' => 'BANKNIFTY24MAYFUT', 'entry' => 48200.0, 'scale_in' => 48080.0, 'exit' => 47950.0, 'quantity' => 25.0],
            ['day' => 8,  'symbol' => 'NIFTY24MAYFUT', 'entry' => 22680.0, 'scale_in' => 22600.0, 'exit' => 22510.0, 'quantity' => 50.0],
        ];

        foreach ($trades as $ordinal => $trade) {
            $dayOffset = -$trade['day'];

            $plannedAt = $clock->sessionOpen($dayOffset)->subMinutes(20);
            $openedAt  = $clock->sessionOpen($dayOffset)->addMinutes(35);
            $scaleAt   = $openedAt->addMinutes(45);
            $exitAt    = $openedAt->addHours(2);
            $reviewAt  = $clock->sessionClose($dayOffset)->addHours(2);

            $entryQty   = $trade['quantity'];
            $scaleQty   = $trade['quantity'];
            $totalQty   = $entryQty + $scaleQty;
            $avgEntry   = (($entryQty * $trade['entry']) + ($scaleQty * $trade['scale_in'])) / $totalQty;
            $pnl        = round(($trade['exit'] - $avgEntry) * $totalQty, 2);
            $riskPerUnit = $trade['entry'] - ($trade['entry'] - 100.0);
            $realizedR  = round(($pnl / $totalQty) / max($riskPerUnit, 0.01), 2);

            $execution = $this->execution->create(
                user: $user,
                version: $version,
                symbol: $trade['symbol'],
                market: Market::NSE,
                direction: Direction::Long,
                plannedAt: $plannedAt,
                openedAt: $openedAt,
                closedAt: $exitAt,
                status: ExecutionStatus::Closed,
                plannedQuantity: $entryQty,
                plannedEntry: $trade['entry'],
                plannedStop: $trade['entry'] - 100.0,
                plannedTarget: $trade['entry'] + 200.0,
                realizedPnl: $pnl,
                realizedR: $realizedR,
                scenario: self::ID,
                persona: self::PERSONA,
                payload: ['narrative_index' => $ordinal + 1, 'narrative_day' => $trade['day']],
            );

            $this->leg->create(
                execution: $execution,
                kind: LegKind::Entry,
                side: LegSide::Buy,
                quantity: $entryQty,
                price: $trade['entry'],
                executedAt: $openedAt,
                scenario: self::ID,
                persona: self::PERSONA,
                payload: ['narrative_role' => 'initial_entry'],
            );

            $scaleLeg = $this->leg->create(
                execution: $execution,
                kind: LegKind::ScaleIn,
                side: LegSide::Buy,
                quantity: $scaleQty,
                price: $trade['scale_in'],
                executedAt: $scaleAt,
                scenario: self::ID,
                persona: self::PERSONA,
                notes: 'Added at worse price after pullback failed.',
                payload: ['narrative_role' => 'averaging_in'],
            );

            $this->leg->create(
                execution: $execution,
                kind: LegKind::Exit,
                side: LegSide::Sell,
                quantity: $totalQty,
                price: $trade['exit'],
                executedAt: $exitAt,
                scenario: self::ID,
                persona: self::PERSONA,
                payload: ['narrative_role' => 'capitulation_exit'],
            );

            $this->signal->create(
                execution: $execution,
                type: BehavioralSignalType::AveragedLoser,
                tier: BehavioralSignalTier::Mechanical,
                category: BehavioralSignalCategory::PositionManagement,
                source: BehavioralSignalSource::TradeLegs,
                status: BehavioralSignalStatus::Detected,
                detectionMode: BehavioralSignalDetectionMode::Automatic,
                confidence: 0.95,
                detectedAt: $scaleAt,
                evidence: [
                    'reason' => 'Scale-in was added at a worse price than the previous average entry.',
                    'scale_in_leg_id' => $scaleLeg->id,
                    'direction' => Direction::Long->value,
                    'previous_average_entry' => (string) $trade['entry'],
                    'scale_in_price' => (string) $trade['scale_in'],
                    'scale_in_quantity' => (string) $scaleQty,
                ],
                scenario: self::ID,
                persona: self::PERSONA,
                ordinal: $ordinal + 1,
                severity: BehavioralSignalSeverity::Medium,
                ruleKey: 'mechanical.averaged_loser.v1',
                ruleVersion: '1',
                payload: ['narrative_index' => $ordinal + 1],
            );

            $this->journal->create(
                execution: $execution,
                createdAt: $exitAt->addMinutes(20),
                setupType: SetupType::Pullback,
                confidenceRating: 4,
                emotionBefore: EmotionState::Confident,
                emotionAfter: EmotionState::Frustrated,
                executionNotes: 'Pullback held briefly then rolled over. Added size hoping for a snap-back.',
                mistakes: 'Added size when thesis was already breaking down.',
                lessons: 'Respect the original stop. No add-ons into losers.',
                scenario: self::ID,
                persona: self::PERSONA,
            );

            $this->review->create(
                execution: $execution,
                submittedAt: $reviewAt,
                followedPlan: PlanAdherenceAnswer::No,
                wouldRepeat: RepeatSetupAnswer::OnlyWithChanges,
                confidenceBefore: 4,
                confidenceAfter: 2,
                executionQuality: 2,
                discipline: 2,
                dominantEmotion: ReviewEmotion::Frustrated,
                emotionIntensity: 4,
                mistakeType: ReviewMistakeType::Sizing,
                strengthType: null,
                biggestMistake: 'Averaged into a loser instead of honoring the stop.',
                lessonLearned: 'Stop means stop. Size belongs to the plan, not to hope.',
                scenario: self::ID,
                persona: self::PERSONA,
            );

            $this->workflowEvent->create(
                user: $user,
                eventType: 'execution.opened',
                subjectType: 'execution',
                subjectId: $execution->id,
                context: ['symbol' => $trade['symbol']],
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

            $this->workflowEvent->create(
                user: $user,
                eventType: 'journal.saved',
                subjectType: 'execution',
                subjectId: $execution->id,
                context: ['discipline_score' => 2],
                happenedAt: $reviewAt,
                scenario: self::ID,
                persona: self::PERSONA,
                sessionOrdinal: $ordinal + 1,
            );
        }
    }
}
