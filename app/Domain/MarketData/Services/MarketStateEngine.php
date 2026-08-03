<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\Contracts\StateDetector;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\InstrumentProfile;
use App\Domain\MarketData\DTOs\LiquidityContext;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\DTOs\MarketStateReading;
use App\Domain\MarketData\DTOs\MarketStateResult;
use App\Domain\MarketData\Enums\MarketState;
use Carbon\CarbonImmutable;

/**
 * MSE-1A · the orchestrator. Pure and deterministic: resolves the instrument
 * profile, derives the normalized feature vector, runs the four detectors, takes the
 * argmax, composes confidence (fit · margin · persistence), and applies hysteresis
 * so the reported state does not flap on a single-bar blip. Derive-on-read — no
 * caching, no persistence (MSE-1A §1). The `$liquidity` seam is accepted and ignored
 * (reserved for LE-1).
 *
 * Hysteresis is self-contained: the engine re-runs the argmax across a short window
 * of trailing evaluation points (each over the candles up to that bar), so the
 * committed state, the prior state, and any in-progress transition are all derived
 * from the candle history itself — making classify() reproducible from candles alone.
 */
final class MarketStateEngine
{
    /** @param array<int, StateDetector> $detectors */
    public function __construct(
        private readonly MarketDataProvider $provider,
        private readonly InstrumentProfileRegistry $registry,
        private readonly MarketFeatureSet $featureSet,
        private readonly array $detectors,
    ) {}

    /** @var array<string, MarketStateResult> minute-bucketed memo — Summary + Opportunity share one classify */
    private array $classifyMemo = [];

    public function classify(
        string $instrument,
        ?CarbonImmutable $asOf = null,
        ?LiquidityContext $liquidity = null,
    ): MarketStateResult {
        $asOf ??= CarbonImmutable::now();
        // Liquidity context is reserved/ignored today — exclude from the key.
        $key = strtoupper($instrument).'|'.$asOf->startOfMinute()->toIso8601String();
        if (isset($this->classifyMemo[$key])) {
            return $this->classifyMemo[$key];
        }

        $profile = $this->registry->for($instrument);

        $candles = $this->provider->getCandles(
            new MarketInstrument($profile->symbol, $profile->market),
            $asOf->subDays(30),
            $asOf,
            $profile->workingTimeframe,
        );

        return $this->classifyMemo[$key] = $this->classifyFromCandles($candles, $profile, $asOf, $instrument);
    }

    /**
     * The pure core — drive this directly from fixtures in tests.
     *
     * @param array<int, Candle> $candles
     */
    public function classifyFromCandles(
        array $candles,
        InstrumentProfile $profile,
        CarbonImmutable $asOf,
        string $instrument,
    ): MarketStateResult {
        $candles = $this->sortedUpTo($candles, $asOf);
        $n = count($candles);

        if ($n === 0) {
            return MarketStateResult::unknown($instrument, $asOf, $profile->workingTimeframe, 'NO_PRICE_DATA');
        }

        $lastBarAt = $candles[$n - 1]->timestamp;
        if (abs($lastBarAt->diffInMinutes($asOf)) > $profile->staleAfterMinutes) {
            return MarketStateResult::unknown($instrument, $asOf, $profile->workingTimeframe, 'STALE_DATA');
        }

        if ($n < $profile->warmupBars) {
            return MarketStateResult::unknown($instrument, $asOf, $profile->workingTimeframe, 'WARMUP');
        }

        $sequence = $this->evaluationSequence($candles, $profile, $n);
        $committed = $this->resolveCommitted($sequence, $profile);

        return $this->assemble($committed, $sequence, $profile, $asOf, $instrument);
    }

    /**
     * Raw argmax + per-state readings at each trailing evaluation point.
     *
     * @param array<int, Candle> $candles
     * @return array<int, array{state: MarketState, at: CarbonImmutable, readings: array<string, MarketStateReading>, argmax: MarketStateReading}>
     */
    private function evaluationSequence(array $candles, InstrumentProfile $profile, int $n): array
    {
        // The window must reach back far enough to span a prior regime: after a regime
        // change the old state stays argmax only until the new bars fill the lookback,
        // so we evaluate ≥ several lookbacks of trailing bars (capped for cost) — that
        // is what lets previousState/stateSince be recovered from the candles alone.
        $window = min(120, max($profile->dwellBars * 4, 4 * $profile->trendLookback));
        $start = max($profile->warmupBars - 1, $n - 1 - $window);

        $sequence = [];
        for ($idx = $start; $idx < $n; $idx++) {
            $sub = array_slice($candles, 0, $idx + 1);
            $features = $this->featureSet->build($sub, $profile, $candles[$idx]->timestamp);
            $readings = $this->readingsAt($features, $profile);
            $argmax = $this->argmax($readings);

            $sequence[] = [
                'state' => $argmax->state,
                'at' => $candles[$idx]->timestamp,
                'readings' => $readings,
                'argmax' => $argmax,
            ];
        }

        return $sequence;
    }

    /**
     * Walk the raw sequence applying dwell + switch-margin hysteresis.
     *
     * @param array<int, array{state: MarketState, at: CarbonImmutable, readings: array<string, MarketStateReading>, argmax: MarketStateReading}> $sequence
     * @return array{state: MarketState, sinceIdx: int, previous: ?MarketState}
     */
    private function resolveCommitted(array $sequence, InstrumentProfile $profile): array
    {
        $committed = $sequence[0]['state'];
        $sinceIdx = 0;
        $previous = null;

        $runState = $sequence[0]['state'];
        $runLen = 1;

        for ($i = 1, $m = count($sequence); $i < $m; $i++) {
            if ($sequence[$i]['state'] === $runState) {
                $runLen++;
            } else {
                $runState = $sequence[$i]['state'];
                $runLen = 1;
            }

            if ($runState !== $committed && $runLen >= $profile->dwellBars) {
                $fitNew = $sequence[$i]['readings'][$runState->value]->fit;
                $fitOld = $sequence[$i]['readings'][$committed->value]->fit ?? 0.0;

                if ($fitNew - $fitOld >= $profile->switchMargin) {
                    $previous = $committed;
                    $committed = $runState;
                    $sinceIdx = $i - $runLen + 1;
                }
            }
        }

        return ['state' => $committed, 'sinceIdx' => $sinceIdx, 'previous' => $previous];
    }

    /**
     * @param array{state: MarketState, sinceIdx: int, previous: ?MarketState} $committed
     * @param array<int, array{state: MarketState, at: CarbonImmutable, readings: array<string, MarketStateReading>, argmax: MarketStateReading}> $sequence
     */
    private function assemble(
        array $committed,
        array $sequence,
        InstrumentProfile $profile,
        CarbonImmutable $asOf,
        string $instrument,
    ): MarketStateResult {
        $final = $sequence[count($sequence) - 1];
        $committedState = $committed['state'];
        $primaryReading = $final['readings'][$committedState->value];

        // Confidence from the committed state's reading at the final bar.
        $committedFit = $primaryReading->fit;
        $bestOther = 0.0;
        foreach ($final['readings'] as $stateValue => $reading) {
            if ($stateValue !== $committedState->value) {
                $bestOther = max($bestOther, $reading->fit);
            }
        }
        $margin = $committedFit > 0 ? max(0.0, min(1.0, ($committedFit - $bestOther) / $committedFit)) : 0.0;

        $tailRunCommitted = $this->tailRun($sequence, $committedState);
        $persistenceBonus = $tailRunCommitted >= $profile->dwellBars ? 0.05 : 0.0;

        $confidence = 0.65 * $committedFit + 0.35 * $margin + $persistenceBonus;
        $primaryReading = $primaryReading->withConfidence($confidence);

        // Pending transition: the tail run differs from the committed state.
        $pendingState = null;
        $progress = 0.0;
        $tailState = $final['state'];
        if ($tailState !== $committedState) {
            $pendingState = $tailState;
            $progress = min(1.0, $this->tailRun($sequence, $tailState) / max(1, $profile->dwellBars));
        }

        return new MarketStateResult(
            instrument: $instrument,
            asOf: $asOf,
            timeframe: $profile->workingTimeframe,
            primary: $primaryReading,
            pendingState: $pendingState,
            transitionProgress: $progress,
            previousState: $committed['previous'],
            stateSince: $sequence[$committed['sinceIdx']]['at'],
            reason: null,
            engineVersion: MarketStateResult::VERSION,
        );
    }

    /**
     * @param array<int, array{state: MarketState, ...}> $sequence
     */
    private function tailRun(array $sequence, MarketState $state): int
    {
        $run = 0;
        for ($i = count($sequence) - 1; $i >= 0; $i--) {
            if ($sequence[$i]['state'] === $state) {
                $run++;
            } else {
                break;
            }
        }

        return $run;
    }

    /**
     * @return array<string, MarketStateReading> keyed by state value
     */
    private function readingsAt(\App\Domain\MarketData\DTOs\MarketFeatures $features, InstrumentProfile $profile): array
    {
        $map = [];
        foreach ($this->detectors as $detector) {
            $reading = $detector->detect($features, $profile);
            $map[$reading->state->value] = $reading;
        }

        return $map;
    }

    /** @param array<string, MarketStateReading> $readings */
    private function argmax(array $readings): MarketStateReading
    {
        $best = null;
        foreach ($readings as $reading) {
            if ($best === null || $reading->fit > $best->fit) {
                $best = $reading;
            }
        }

        return $best;
    }

    /**
     * @param array<int, Candle> $candles
     * @return array<int, Candle>
     */
    private function sortedUpTo(array $candles, CarbonImmutable $asOf): array
    {
        $candles = array_values(array_filter($candles, static fn (Candle $c) => $c->timestamp->lte($asOf)));
        usort($candles, static fn (Candle $a, Candle $b) => $a->timestamp <=> $b->timestamp);

        return $candles;
    }
}
