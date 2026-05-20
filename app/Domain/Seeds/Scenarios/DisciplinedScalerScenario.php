<?php

namespace App\Domain\Seeds\Scenarios;

use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalDetectionMode;
use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Evidence\Enums\EvidenceCategory;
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
use App\Domain\Review\Enums\ReviewStrengthType;
use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Contracts\CanonicalScenario;
use App\Domain\Seeds\Fixtures\EvidenceFixture;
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

final class DisciplinedScalerScenario implements CanonicalScenario
{
    public const ID = 'disciplined_scaler';
    public const PERSONA = 'alice';

    public function __construct(
        private readonly StrategyFixture $strategy,
        private readonly StrategyVersionFixture $version,
        private readonly ExecutionFixture $execution,
        private readonly LegFixture $leg,
        private readonly SignalFixture $signal,
        private readonly ReviewFixture $review,
        private readonly JournalFixture $journal,
        private readonly WorkflowEventFixture $workflowEvent,
        private readonly EvidenceFixture $evidence,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function description(): string
    {
        return 'Alice adds size only after the position is working. Four closed long trades, each with a scale-in at a price that improved on the initial entry, all closed at a profit. Reviews show high discipline and plan adherence.';
    }

    public function expectedSignals(): array
    {
        return [
            ['type' => BehavioralSignalType::ScaledWinner->value, 'min_count' => 4],
        ];
    }

    public function expectedMetrics(): array
    {
        return [
            ['key' => 'closed_executions', 'approximate_value' => 4],
            ['key' => 'winning_executions', 'approximate_value' => 4],
            ['key' => 'review_versions_with_high_discipline', 'approximate_value' => 4],
        ];
    }

    public function tags(): array
    {
        return ['behavioral', 'position_management', 'disciplined_archetype', 'phase_an_1'];
    }

    public function build(User $user, DeterministicClock $clock): void
    {
        $strategy = $this->strategy->create(
            user: $user,
            name: 'Nifty Trend Continuation',
            scenario: self::ID,
            persona: self::PERSONA,
            description: 'Add-on adds only after the position confirms the move.',
            createdAt: $clock->daysAgo(60),
        );

        $version = $this->version->create(
            strategy: $strategy,
            versionNumber: 1,
            scenario: self::ID,
            persona: self::PERSONA,
            entryRules: 'Enter long on confirmed pullback in uptrend.',
            exitRules: 'Trail stop under prior swing low.',
            riskRules: 'Add size only after initial entry is +0.5R or better.',
            timeframe: '15m',
            markets: [Market::NSE->value],
            isActive: true,
            effectiveFrom: $clock->daysAgo(60),
        );

        $trades = [
            ['day' => 28, 'symbol' => 'NIFTY24MAYFUT', 'entry' => 22300.0, 'scale_in' => 22380.0, 'exit' => 22550.0, 'quantity' => 25.0],
            ['day' => 20, 'symbol' => 'NIFTY24MAYFUT', 'entry' => 22500.0, 'scale_in' => 22570.0, 'exit' => 22720.0, 'quantity' => 25.0],
            ['day' => 13, 'symbol' => 'BANKNIFTY24MAYFUT', 'entry' => 48000.0, 'scale_in' => 48150.0, 'exit' => 48420.0, 'quantity' => 15.0],
            ['day' => 5,  'symbol' => 'NIFTY24MAYFUT', 'entry' => 22650.0, 'scale_in' => 22730.0, 'exit' => 22920.0, 'quantity' => 25.0],
        ];

        $assetRotation = ['chart-1', 'chart-2', 'setup-a'];

        foreach ($trades as $ordinal => $trade) {
            $dayOffset = -$trade['day'];

            $plannedAt = $clock->sessionOpen($dayOffset)->subMinutes(25);
            $openedAt  = $clock->sessionOpen($dayOffset)->addMinutes(30);
            $scaleAt   = $openedAt->addMinutes(60);
            $exitAt    = $openedAt->addHours(3);
            $reviewAt  = $clock->sessionClose($dayOffset)->addHours(1);

            $entryQty   = $trade['quantity'];
            $scaleQty   = $trade['quantity'];
            $totalQty   = $entryQty + $scaleQty;
            $avgEntry   = (($entryQty * $trade['entry']) + ($scaleQty * $trade['scale_in'])) / $totalQty;
            $pnl        = round(($trade['exit'] - $avgEntry) * $totalQty, 2);
            $riskPerUnit = max($trade['entry'] - ($trade['entry'] - 80.0), 0.01);
            $realizedR  = round(($pnl / $totalQty) / $riskPerUnit, 2);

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
                plannedStop: $trade['entry'] - 80.0,
                plannedTarget: $trade['entry'] + 250.0,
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
                notes: 'Added after initial entry confirmed +0.5R move.',
                payload: ['narrative_role' => 'confirmation_scale_in'],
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
                payload: ['narrative_role' => 'trailing_stop_exit'],
            );

            $this->signal->create(
                execution: $execution,
                type: BehavioralSignalType::ScaledWinner,
                tier: BehavioralSignalTier::Mechanical,
                category: BehavioralSignalCategory::PositionManagement,
                source: BehavioralSignalSource::TradeLegs,
                status: BehavioralSignalStatus::Detected,
                detectionMode: BehavioralSignalDetectionMode::Automatic,
                confidence: 0.95,
                detectedAt: $scaleAt,
                evidence: [
                    'reason' => 'Scale-in was added at a favorable price versus the previous average entry.',
                    'scale_in_leg_id' => $scaleLeg->id,
                    'direction' => Direction::Long->value,
                    'previous_average_entry' => (string) $trade['entry'],
                    'scale_in_price' => (string) $trade['scale_in'],
                    'scale_in_quantity' => (string) $scaleQty,
                ],
                scenario: self::ID,
                persona: self::PERSONA,
                ordinal: $ordinal + 1,
                severity: BehavioralSignalSeverity::Info,
                ruleKey: 'mechanical.scaled_winner.v1',
                ruleVersion: '1',
            );

            $this->journal->create(
                execution: $execution,
                createdAt: $exitAt->addMinutes(15),
                setupType: SetupType::TrendContinuation,
                confidenceRating: 4,
                emotionBefore: EmotionState::Calm,
                emotionAfter: EmotionState::Confident,
                executionNotes: 'Pullback held, trend reasserted. Added at confirmation.',
                mistakes: null,
                lessons: 'Discipline on the scale-in trigger paid off.',
                scenario: self::ID,
                persona: self::PERSONA,
            );

            $this->review->create(
                execution: $execution,
                submittedAt: $reviewAt,
                followedPlan: PlanAdherenceAnswer::Yes,
                wouldRepeat: RepeatSetupAnswer::Yes,
                confidenceBefore: 4,
                confidenceAfter: 5,
                executionQuality: 5,
                discipline: 5,
                dominantEmotion: ReviewEmotion::Confident,
                emotionIntensity: 3,
                mistakeType: ReviewMistakeType::None,
                strengthType: ReviewStrengthType::Patience,
                biggestMistake: null,
                lessonLearned: 'Wait for the +0.5R confirmation before adding.',
                scenario: self::ID,
                persona: self::PERSONA,
            );

            $this->evidence->create(
                execution: $execution,
                assetSlug: $assetRotation[$ordinal % count($assetRotation)],
                category: EvidenceCategory::Setup,
                capturedAt: $plannedAt,
                scenario: self::ID,
                persona: self::PERSONA,
                caption: 'Pullback setup screenshot.',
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
        }
    }
}
