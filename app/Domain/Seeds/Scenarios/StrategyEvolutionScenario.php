<?php

namespace App\Domain\Seeds\Scenarios;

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
use App\Domain\Seeds\Fixtures\ExecutionFixture;
use App\Domain\Seeds\Fixtures\JournalFixture;
use App\Domain\Seeds\Fixtures\LegFixture;
use App\Domain\Seeds\Fixtures\ReviewFixture;
use App\Domain\Seeds\Fixtures\StrategyFixture;
use App\Domain\Seeds\Fixtures\StrategyVersionFixture;
use App\Domain\Seeds\Fixtures\WorkflowEventFixture;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;

final class StrategyEvolutionScenario implements CanonicalScenario
{
    public const ID = 'strategy_evolution';
    public const PERSONA = 'eve';

    public function __construct(
        private readonly StrategyFixture $strategy,
        private readonly StrategyVersionFixture $version,
        private readonly ExecutionFixture $execution,
        private readonly LegFixture $leg,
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
        return 'Eve iterates a single strategy across three versions over 90 days. v1 baseline performance, v2 tightens entry filter, v3 adds stop discipline. Expectancy improves monotonically v1 -> v2 -> v3 by construction.';
    }

    public function expectedSignals(): array
    {
        return [];
    }

    public function expectedMetrics(): array
    {
        return [
            ['key' => 'strategy_versions', 'approximate_value' => 3],
            ['key' => 'closed_executions_total', 'approximate_value' => 14],
        ];
    }

    public function tags(): array
    {
        return ['strategy_evolution', 'phase_an_1'];
    }

    public function build(User $user, DeterministicClock $clock): void
    {
        $strategy = $this->strategy->create(
            user: $user,
            name: 'Range Mean Reversion',
            scenario: self::ID,
            persona: self::PERSONA,
            description: 'Mean reversion on bracketed range days.',
            createdAt: $clock->daysAgo(95),
        );

        $v1 = $this->version->create(
            strategy: $strategy,
            versionNumber: 1,
            scenario: self::ID,
            persona: self::PERSONA,
            entryRules: 'Fade extremes of the prior-day range.',
            exitRules: 'Target the midpoint.',
            riskRules: 'Stop at 0.5 ATR beyond extreme.',
            timeframe: '15m',
            markets: [Market::NSE->value],
            isActive: false,
            effectiveFrom: $clock->daysAgo(90),
            payload: ['version_role' => 'baseline'],
        );

        $v2 = $this->version->create(
            strategy: $strategy,
            versionNumber: 2,
            scenario: self::ID,
            persona: self::PERSONA,
            entryRules: 'Fade extremes only when volume divergence confirms.',
            exitRules: 'Target the midpoint.',
            riskRules: 'Stop at 0.5 ATR beyond extreme.',
            timeframe: '15m',
            markets: [Market::NSE->value],
            isActive: false,
            effectiveFrom: $clock->daysAgo(60),
            payload: ['version_role' => 'volume_filter'],
        );

        $v3 = $this->version->create(
            strategy: $strategy,
            versionNumber: 3,
            scenario: self::ID,
            persona: self::PERSONA,
            entryRules: 'Fade extremes only with volume divergence + confirmed rejection wick.',
            exitRules: 'Scale half at midpoint, trail balance to prior high/low.',
            riskRules: 'Stop at 0.3 ATR beyond extreme. Tighter risk.',
            timeframe: '15m',
            markets: [Market::NSE->value],
            isActive: true,
            effectiveFrom: $clock->daysAgo(30),
            payload: ['version_role' => 'rejection_wick'],
        );

        // v1 trades: days -85 to -65, mixed outcomes (3 wins, 2 losses).
        $this->buildBatch($user, $v1, [
            ['day' => 85, 'symbol' => 'NIFTY24MARFUT', 'pnl' => 1200.0, 'r' => 0.4, 'win' => true],
            ['day' => 80, 'symbol' => 'NIFTY24MARFUT', 'pnl' => -800.0, 'r' => -1.0, 'win' => false],
            ['day' => 75, 'symbol' => 'BANKNIFTY24MARFUT', 'pnl' => 1500.0, 'r' => 0.6, 'win' => true],
            ['day' => 70, 'symbol' => 'NIFTY24MARFUT', 'pnl' => 800.0, 'r' => 0.3, 'win' => true],
            ['day' => 66, 'symbol' => 'NIFTY24MARFUT', 'pnl' => -900.0, 'r' => -1.0, 'win' => false],
        ], $clock, 'v1');

        // v2 trades: days -55 to -35, improved (3 wins, 1 loss).
        $this->buildBatch($user, $v2, [
            ['day' => 55, 'symbol' => 'NIFTY24APRFUT', 'pnl' => 1400.0, 'r' => 0.7, 'win' => true],
            ['day' => 48, 'symbol' => 'NIFTY24APRFUT', 'pnl' => 1100.0, 'r' => 0.5, 'win' => true],
            ['day' => 42, 'symbol' => 'BANKNIFTY24APRFUT', 'pnl' => -600.0, 'r' => -1.0, 'win' => false],
            ['day' => 36, 'symbol' => 'NIFTY24APRFUT', 'pnl' => 1700.0, 'r' => 0.9, 'win' => true],
        ], $clock, 'v2');

        // v3 trades: days -25 to -5, strong (5 wins, 0 losses).
        $this->buildBatch($user, $v3, [
            ['day' => 25, 'symbol' => 'NIFTY24MAYFUT', 'pnl' => 2100.0, 'r' => 1.4, 'win' => true],
            ['day' => 20, 'symbol' => 'NIFTY24MAYFUT', 'pnl' => 1800.0, 'r' => 1.2, 'win' => true],
            ['day' => 15, 'symbol' => 'BANKNIFTY24MAYFUT', 'pnl' => 2400.0, 'r' => 1.5, 'win' => true],
            ['day' => 10, 'symbol' => 'NIFTY24MAYFUT', 'pnl' => 1600.0, 'r' => 1.1, 'win' => true],
            ['day' => 5,  'symbol' => 'NIFTY24MAYFUT', 'pnl' => 2000.0, 'r' => 1.3, 'win' => true],
        ], $clock, 'v3');
    }

    /**
     * @param  list<array{day: int, symbol: string, pnl: float, r: float, win: bool}>  $trades
     */
    private function buildBatch(
        User $user,
        StrategyVersion $version,
        array $trades,
        DeterministicClock $clock,
        string $versionLabel,
    ): void {
        $startingOrdinal = match ($versionLabel) {
            'v1' => 0,
            'v2' => 100,
            'v3' => 200,
            default => 300,
        };

        foreach ($trades as $idx => $trade) {
            $ordinal = $startingOrdinal + $idx;
            $dayOffset = -$trade['day'];

            $plannedAt = $clock->sessionOpen($dayOffset)->subMinutes(15);
            $openedAt  = $clock->sessionOpen($dayOffset)->addMinutes(45);
            $exitAt    = $openedAt->addHours(2);
            $reviewAt  = $clock->sessionClose($dayOffset)->addHours(1);

            $entryPrice = $trade['pnl'] > 0 ? 22500.0 : 22500.0;
            $quantity = 25.0;
            $perUnitMove = ($trade['pnl']) / $quantity;
            $exitPrice = $entryPrice + $perUnitMove;
            $stopPrice = $entryPrice - 60.0;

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
                plannedQuantity: $quantity,
                plannedEntry: $entryPrice,
                plannedStop: $stopPrice,
                plannedTarget: $entryPrice + 100.0,
                realizedPnl: $trade['pnl'],
                realizedR: $trade['r'],
                scenario: self::ID,
                persona: self::PERSONA,
                payload: ['version_label' => $versionLabel, 'narrative_day' => $trade['day']],
            );

            $this->leg->create(
                execution: $execution,
                kind: LegKind::Entry,
                side: LegSide::Buy,
                quantity: $quantity,
                price: $entryPrice,
                executedAt: $openedAt,
                scenario: self::ID,
                persona: self::PERSONA,
                payload: ['version_label' => $versionLabel],
            );

            $this->leg->create(
                execution: $execution,
                kind: LegKind::Exit,
                side: LegSide::Sell,
                quantity: $quantity,
                price: $exitPrice,
                executedAt: $exitAt,
                scenario: self::ID,
                persona: self::PERSONA,
                payload: ['version_label' => $versionLabel],
            );

            $this->journal->create(
                execution: $execution,
                createdAt: $exitAt->addMinutes(15),
                setupType: SetupType::Range,
                confidenceRating: $trade['win'] ? 4 : 3,
                emotionBefore: EmotionState::Calm,
                emotionAfter: $trade['win'] ? EmotionState::Confident : EmotionState::Uncertain,
                executionNotes: $trade['win'] ? 'Range held; midpoint reached.' : 'Range broke; stopped out.',
                mistakes: $trade['win'] ? null : 'Did not wait for confirmation.',
                lessons: 'Track which filter signal preceded the move.',
                scenario: self::ID,
                persona: self::PERSONA,
            );

            $this->review->create(
                execution: $execution,
                submittedAt: $reviewAt,
                followedPlan: PlanAdherenceAnswer::Yes,
                wouldRepeat: RepeatSetupAnswer::Yes,
                confidenceBefore: 3,
                confidenceAfter: $trade['win'] ? 4 : 3,
                executionQuality: $trade['win'] ? 4 : 3,
                discipline: 4,
                dominantEmotion: $trade['win'] ? ReviewEmotion::Calm : ReviewEmotion::Uncertain,
                emotionIntensity: 3,
                mistakeType: $trade['win'] ? ReviewMistakeType::None : ReviewMistakeType::Entry,
                strengthType: $trade['win'] ? ReviewStrengthType::EntryQuality : null,
                biggestMistake: $trade['win'] ? null : 'Acted on extreme without confirmation.',
                lessonLearned: 'Confirmation filters reduce false signals.',
                scenario: self::ID,
                persona: self::PERSONA,
            );

            $this->workflowEvent->create(
                user: $user,
                eventType: 'execution.opened',
                subjectType: 'execution',
                subjectId: $execution->id,
                context: ['version' => $versionLabel],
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
                context: ['version' => $versionLabel, 'realized_pnl' => $trade['pnl']],
                happenedAt: $exitAt,
                scenario: self::ID,
                persona: self::PERSONA,
                sessionOrdinal: $ordinal + 1,
            );
        }
    }
}
