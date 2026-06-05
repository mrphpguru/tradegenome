<?php

namespace App\Domain\Insights\Services;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Insights\Builders\BehavioralSignalContextBuilder;
use App\Domain\Insights\Builders\DisciplineEvolutionBuilder;
use App\Domain\Insights\Builders\EntryRhythmBuilder;
use App\Domain\Insights\Builders\ExecutionVsHistoryBuilder;
use App\Domain\Insights\Builders\ExpectancyEvolutionBuilder;
use App\Domain\Insights\Builders\FormErgonomicsBuilder;
use App\Domain\Insights\Builders\HoldDurationVsHistoryBuilder;
use App\Domain\Insights\Builders\PlanAdherenceBuilder;
use App\Domain\Insights\Builders\ReflectionRhythmBuilder;
use App\Domain\Insights\Builders\ScaleInBehaviorShiftBuilder;
use App\Domain\Insights\Cards\InsightCard;
use App\Domain\Strategy\Models\Strategy;
use App\Models\User;

/**
 * Sole public entry point for the Insights layer.
 *
 * Mirrors AnalyticsService — thin facade, no logic of its own.
 * Livewire components and any future caller speak only to this class.
 *
 * Method names map to UI surfaces (forExecutionReview, forStrategyShow,
 * etc.) so the consumer is asking "give me the cards for this surface"
 * not "compose these specific builders."
 */
final class InsightService
{
    public function __construct(
        private readonly ExecutionVsHistoryBuilder $executionVsHistory,
        private readonly HoldDurationVsHistoryBuilder $holdDuration,
        private readonly BehavioralSignalContextBuilder $signalContext,
        private readonly ExpectancyEvolutionBuilder $expectancyEvolution,
        private readonly DisciplineEvolutionBuilder $disciplineEvolution,
        private readonly ScaleInBehaviorShiftBuilder $scaleInBehaviorShift,
        private readonly ReflectionRhythmBuilder $reflectionRhythm,
        private readonly EntryRhythmBuilder $entryRhythm,
        private readonly FormErgonomicsBuilder $formErgonomics,
        private readonly PlanAdherenceBuilder $planAdherence,
    ) {
    }

    /**
     * Cards rendered on the Execution Review surface for one closed
     * execution. Order is the order rows appear in the UI.
     *
     * @return list<InsightCard>
     */
    public function forExecutionReview(StrategyExecution $execution): array
    {
        $cards = [];

        $execHistory = $this->executionVsHistory->build($execution);
        if ($execHistory !== null) {
            $cards[] = $execHistory;
        }

        $holdDuration = $this->holdDuration->build($execution);
        if ($holdDuration !== null) {
            $cards[] = $holdDuration;
        }

        foreach ($this->signalContext->build($execution) as $signalCard) {
            $cards[] = $signalCard;
        }

        return $cards;
    }

    /**
     * Cards rendered on the Strategy Pages surface — evolution-level
     * narrative across versions. Single-version strategies produce zero
     * cards (no evolution to narrate); the strategy page already shows
     * the version list elsewhere.
     *
     * @return list<InsightCard>
     */
    public function forStrategyShow(Strategy $strategy): array
    {
        $cards = [];

        foreach ([
            $this->expectancyEvolution,
            $this->disciplineEvolution,
            $this->scaleInBehaviorShift,
        ] as $builder) {
            $card = $builder->build($strategy);
            if ($card !== null) {
                $cards[] = $card;
            }
        }

        return $cards;
    }

    /**
     * Cards rendered on the Workflow Reflection surface (trader
     * dashboard). All three cards always appear — operational rhythm
     * cards intentionally render the insufficient-sample state so the
     * trader sees what kind of activity would unlock each measurement.
     *
     * @return list<InsightCard>
     */
    public function forWorkflowReflection(User $user): array
    {
        return [
            $this->reflectionRhythm->build($user),
            $this->entryRhythm->build($user),
            $this->formErgonomics->build($user),
        ];
    }

    /**
     * Plan-adherence card — rendered on the trader dashboard alongside
     * the workflow rhythm cards, but on its own 30-day window because
     * reviewed trades arrive slower than the form actions that feed
     * the rhythm surface.
     *
     * Returned as a list (not a bare card) for parity with the other
     * surface methods and so the blade can iterate uniformly even when
     * future iterations split this into multiple cards.
     *
     * @return list<InsightCard>
     */
    public function forPlanAdherence(User $user): array
    {
        return [
            $this->planAdherence->build($user),
        ];
    }
}
