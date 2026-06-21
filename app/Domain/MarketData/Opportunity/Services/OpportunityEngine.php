<?php

namespace App\Domain\MarketData\Opportunity\Services;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\MarketFeatures;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\DTOs\MarketStateResult;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Opportunity\DTOs\OpportunityReading;
use App\Domain\MarketData\Opportunity\DTOs\OpportunityReliability;
use App\Domain\MarketData\Opportunity\DTOs\OpportunityResult;
use App\Domain\MarketData\Services\InstrumentProfileRegistry;
use App\Domain\MarketData\Services\MarketFeatureSet;
use App\Domain\MarketData\Services\MarketStateEngine;
use Carbon\CarbonImmutable;

/**
 * OE-1 · the orchestrator. Sits above MSE and composes the environment with the
 * trader's own record:
 *
 *   MSE.classify → OpportunityDetector → OpportunityLifecycle → Reliability → OpportunityResult
 *
 * Derive-on-read (no caching, no opportunity_snapshots — MVP). The selection (detector
 * + lifecycle) is a pure function of MSE + price features, so it is deterministic; the
 * trader's record only colours the displayed strength, never the selection. MSE Unknown
 * short-circuits to NoOpportunity — OE never asserts a setup the environment engine
 * can't stand behind.
 */
final class OpportunityEngine
{
    /** Score blend (§5): half the setup's own fit, a third the regime quality, a fifth the trader's edge. */
    private const W_FIT = 0.50;
    private const W_ENVIRONMENT = 0.30;
    private const W_PERSONAL = 0.20;

    public function __construct(
        private readonly MarketStateEngine $marketState,
        private readonly MarketDataProvider $provider,
        private readonly InstrumentProfileRegistry $registry,
        private readonly MarketFeatureSet $featureSet,
        private readonly OpportunityDetector $detector,
        private readonly OpportunityLifecycle $lifecycle,
        private readonly OpportunityReliabilityService $reliability,
    ) {}

    public function forInstrument(
        int $userId,
        string $instrument,
        ?CarbonImmutable $asOf = null,
    ): OpportunityResult {
        $asOf ??= CarbonImmutable::now();
        $profile = $this->registry->for($instrument);
        $timeframe = $profile->workingTimeframe;

        $state = $this->marketState->classify($instrument, $asOf);

        if (! $state->primary->state->isClassified()) {
            return OpportunityResult::noOpportunity(
                $instrument, $asOf, $timeframe, $state->reason ?? 'MSE_UNKNOWN', $state->engineVersion,
            );
        }

        $candles = $this->provider->getCandles(
            new MarketInstrument($profile->symbol, $profile->market),
            $asOf->subDays(30),
            $asOf,
            $timeframe,
        );
        $features = $this->featureSet->build($this->sortedUpTo($candles, $asOf), $profile, $asOf);

        $reliability = $this->reliability->forInstrument($userId, $instrument);

        return $this->assemble($state, $features, $reliability, null, $asOf, $instrument, $timeframe);
    }

    /**
     * The pure core — drive directly from fixtures (no provider, no DB). Detection +
     * lifecycle are deterministic; reliability is injected so determinism tests stay
     * DB-free.
     */
    public function assemble(
        MarketStateResult $state,
        MarketFeatures $features,
        OpportunityReliability $reliability,
        ?OpportunityReading $previous,
        CarbonImmutable $asOf,
        string $instrument,
        Timeframe $timeframe,
    ): OpportunityResult {
        if (! $state->primary->state->isClassified()) {
            return OpportunityResult::noOpportunity(
                $instrument, $asOf, $timeframe, $state->reason ?? 'MSE_UNKNOWN', $state->engineVersion,
            );
        }

        $detected = $this->detector->detect($state, $features);
        if ($detected === null) {
            return OpportunityResult::noOpportunity(
                $instrument, $asOf, $timeframe, 'NO_SETUP', $state->engineVersion,
            );
        }

        $assessment = $detected->assessment;
        $stage = $this->lifecycle->stageFor($detected->setup, $assessment->fit, $state, $previous);

        $personalEdge = $reliability->sufficient ? $this->personalEdge($reliability) : 0.5;
        $score = $this->clamp(
            self::W_FIT * $assessment->fit
            + self::W_ENVIRONMENT * $state->primary->confidence
            + self::W_PERSONAL * $personalEdge,
        );

        $reading = new OpportunityReading(
            pattern: $detected->setup->key,
            name: $detected->setup->displayName,
            direction: $assessment->direction,
            stage: $stage->stage,
            stageProgress: $stage->progress,
            stageSince: $stage->since,
            fit: $assessment->fit,
            score: $score,
            displayStrength: round($score * 10, 1),
            thesis: $assessment->thesis,
            evidence: $assessment->evidence,
            reliability: $reliability,
        );

        return new OpportunityResult(
            instrument: $instrument,
            asOf: $asOf,
            timeframe: $timeframe,
            primary: $reading,
            others: [], // Other Opportunities is a later card — deliberately empty in OE-1
            marketStateRef: $state->engineVersion,
            reason: null,
            engineVersion: OpportunityResult::VERSION,
        );
    }

    /** A neutral 0.5 prior when insufficient; otherwise the trader's own win rate + avg-R on one axis. */
    private function personalEdge(OpportunityReliability $reliability): float
    {
        $winComp = $reliability->winRate ?? 0.5;
        $rComp = $reliability->avgR === null ? 0.5 : $this->clamp(0.5 + $reliability->avgR * 0.5);

        return $this->clamp(0.5 * $winComp + 0.5 * $rComp);
    }

    private function clamp(float $x): float
    {
        return max(0.0, min(1.0, $x));
    }

    /**
     * @param  array<int, Candle>  $candles
     * @return array<int, Candle>
     */
    private function sortedUpTo(array $candles, CarbonImmutable $asOf): array
    {
        $candles = array_values(array_filter($candles, static fn (Candle $c) => $c->timestamp->lte($asOf)));
        usort($candles, static fn (Candle $a, Candle $b) => $a->timestamp <=> $b->timestamp);

        return $candles;
    }
}
