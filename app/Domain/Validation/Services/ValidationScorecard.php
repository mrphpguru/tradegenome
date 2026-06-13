<?php

namespace App\Domain\Validation\Services;

use App\Domain\Validation\Contracts\MetricsCalculator;
use App\Domain\Validation\Contracts\ValidationScorecard as ValidationScorecardContract;
use App\Domain\Validation\DTOs\CallOutcome;
use App\Domain\Validation\DTOs\RegimeMetrics;
use App\Domain\Validation\DTOs\ValidationScore;
use App\Domain\Validation\Enums\MetricBasis;
use App\Domain\Validation\Enums\Outcome;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\ValueObjects\TradeResult;
use Carbon\CarbonImmutable;

/**
 * Builds a subject's ValidationScore (Validation context, V4): overall metrics + the
 * per-regime split (the coverage summary) — the first surface that demonstrates the product
 * ("127 calls, 54%, PF 1.21; trending 64%, range 38%"). Derive-on-read, persists nothing.
 * Converts Mode-B CallOutcomes into mode-agnostic TradeResults: percent return is
 * direction-adjusted (so a correct bear call is a positive return); R-multiple is the
 * thesis return ÷ the call's risk (when it stated a stop).
 */
final class ValidationScorecard implements ValidationScorecardContract
{
    /** Canonical order for the regime split. */
    private const REGIME_ORDER = [
        Regime::TrendingUp, Regime::TrendingDown, Regime::Volatile, Regime::RangeBound, Regime::LowVolatility,
    ];

    public function __construct(private readonly MetricsCalculator $calculator) {}

    /** @param CallOutcome[] $outcomes */
    public function build(string $subject, array $outcomes, ?MetricBasis $basis = null): ValidationScore
    {
        usort($outcomes, fn (CallOutcome $a, CallOutcome $b) => $a->call->calledAt <=> $b->call->calledAt);

        $basis ??= $this->detectBasis($outcomes);
        $results = array_map(fn (CallOutcome $o) => $this->toResult($o), $outcomes);

        $overall = $this->calculator->calculate($results, $basis);

        return new ValidationScore(
            subject: $subject,
            overall: $overall,
            byRegime: $this->byRegime($results, $basis),
            confidence: $overall->confidence,
            asOf: CarbonImmutable::now(),
        );
    }

    /** R only if every scored call stated a stop, else percent — and always labelled (decision #3). */
    private function detectBasis(array $outcomes): MetricBasis
    {
        $scored = array_filter($outcomes, fn (CallOutcome $o) => $o->outcome->scored());
        if ($scored === []) {
            return MetricBasis::Percent;
        }
        foreach ($scored as $o) {
            if (! $o->call->hasStop()) {
                return MetricBasis::Percent;
            }
        }

        return MetricBasis::RMultiple;
    }

    private function toResult(CallOutcome $o): TradeResult
    {
        $direction = $o->call->direction;

        if ($o->retClose === null || $o->priceAt === null) {
            return new TradeResult($direction, $o->outcome, $o->regime, holdingBars: $o->holdingBars);
        }

        $thesisReturn = $o->retClose * $direction->sign(); // a correct bear call → positive
        $rMultiple = null;
        if ($o->call->hasStop()) {
            $riskPct = abs($o->priceAt - $o->call->stop) / $o->priceAt * 100;
            if ($riskPct > 0.0) {
                $rMultiple = round($thesisReturn / $riskPct, 4);
            }
        }

        return new TradeResult(
            direction: $direction,
            outcome: $o->outcome,
            regime: $o->regime,
            rMultiple: $rMultiple,
            pct: round($thesisReturn, 2),
            holdingBars: $o->holdingBars,
        );
    }

    /**
     * @param  TradeResult[]  $results
     * @return RegimeMetrics[]  one per known regime that has at least one resolved result
     */
    private function byRegime(array $results, MetricBasis $basis): array
    {
        $rows = [];
        foreach (self::REGIME_ORDER as $regime) {
            $slice = array_values(array_filter(
                $results,
                fn (TradeResult $r) => $r->regime === $regime && $r->outcome !== Outcome::Pending,
            ));
            if ($slice !== []) {
                $rows[] = new RegimeMetrics($regime, $this->calculator->calculate($slice, $basis));
            }
        }

        return $rows;
    }
}
