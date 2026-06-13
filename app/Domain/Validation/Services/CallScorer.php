<?php

namespace App\Domain\Validation\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\Contracts\CallScorer as CallScorerContract;
use App\Domain\Validation\Contracts\RegimeClassifier;
use App\Domain\Validation\DTOs\CallOutcome;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\Outcome;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\ValueObjects\CallSpec;

/**
 * Scores an influencer call against the candles that followed it (Validation context,
 * Mode B). Pure + deterministic: given a CallSpec and forward `Bar`s it produces a
 * CallOutcome — no I/O (the scoring service fetches candles via DatasetGateway). Anchors
 * on the first forward bar's open as the price at the call.
 *
 * Direction-aware:
 *  - outcome via the 0.1% deadband (bull wins on a rise, bear on a fall);
 *  - MFE = best move in the thesis direction (≥0), MAE = worst move against it (≤0).
 */
final class CallScorer implements CallScorerContract
{
    /** Move (%) within which the close is "flat" rather than a directional hit (design rule). */
    private const DEADBAND = 0.1;

    public function __construct(private readonly RegimeClassifier $regimes) {}

    /** @param Bar[] $forwardBars */
    public function score(CallSpec $call, array $forwardBars): CallOutcome
    {
        if ($forwardBars === []) {
            return new CallOutcome($call, Outcome::Pending, Regime::Unknown);
        }

        $priceAt = $forwardBars[0]->open;
        if ($priceAt <= 0.0) {
            return new CallOutcome($call, Outcome::Pending, Regime::Unknown);
        }

        $ret = fn (float $price) => ($price - $priceAt) / $priceAt * 100;
        $closeReturn = $ret($forwardBars[array_key_last($forwardBars)]->close);
        $retHigh = $ret(max(array_map(fn (Bar $b) => $b->high, $forwardBars)));
        $retLow = $ret(min(array_map(fn (Bar $b) => $b->low, $forwardBars)));

        // Favorable/adverse excursions relative to the call's direction.
        [$mfe, $mae] = $call->direction === Direction::Bull
            ? [$retHigh, $retLow]
            : [-$retLow, -$retHigh];

        return new CallOutcome(
            call: $call,
            outcome: $this->outcome($call->direction, $closeReturn),
            regime: $this->regimes->classify($forwardBars),
            priceAt: $priceAt,
            retClose: round($closeReturn, 2),
            mfe: round($mfe, 2),
            mae: round($mae, 2),
            holdingBars: count($forwardBars),
        );
    }

    private function outcome(Direction $direction, float $closeReturn): Outcome
    {
        return match ($direction) {
            Direction::Bull => $closeReturn > self::DEADBAND
                ? Outcome::Correct
                : ($closeReturn < -self::DEADBAND ? Outcome::Incorrect : Outcome::Flat),
            Direction::Bear => $closeReturn < -self::DEADBAND
                ? Outcome::Correct
                : ($closeReturn > self::DEADBAND ? Outcome::Incorrect : Outcome::Flat),
        };
    }
}
