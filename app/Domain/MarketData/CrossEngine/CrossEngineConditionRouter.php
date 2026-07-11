<?php

namespace App\Domain\MarketData\CrossEngine;

use App\Domain\MarketData\OptionStructure\Conditions\OptionConditionEvaluator;
use App\Domain\MarketData\Structure\Strategy\StructureConditionEvaluator;
use Carbon\CarbonInterface;

/**
 * Namespace dispatch (docs/option-structure-engine/04 §6, 09) — the additive seam that lets ONE strategy
 * combine Price.* AND Option.* conditions (the moat). A condition tagged with its engine namespace is
 * routed to that engine's condition evaluator; option conditions are first aligned to the price bar's
 * time by the TemporalAligner so there is no cross-engine look-ahead.
 *
 * This is a strict superset: a price-only condition (no 'engine', or 'engine' => 'price') behaves
 * exactly as before, so existing price strategies and Backtest ≡ Forward parity are unaffected (Rule
 * 18). No engine calls another — the router federates their fact-query evaluators (Rule 10).
 */
final class CrossEngineConditionRouter
{
    public function __construct(
        private readonly StructureConditionEvaluator $price,
        private readonly OptionConditionEvaluator $option,
        private readonly TemporalAligner $aligner,
    ) {}

    /**
     * @param  array<string,mixed>  $cond      condition spec; `engine` = price|option (default price)
     * @param  array<string,mixed>  $bar       the priced bar (as the price evaluator expects)
     */
    public function holds(array $cond, string $symbol, string $timeframe, int $i, array $bar, ?CarbonInterface $barTime = null, ?OptionScope $option = null): bool
    {
        return match ($cond['engine'] ?? 'price') {
            'price' => $this->price->holds($cond, $symbol, $timeframe, $i, $bar),
            'option' => $barTime !== null && $option !== null && $this->holdsOption($cond, $barTime, $option),
            default => false,
        };
    }

    private function holdsOption(array $cond, CarbonInterface $barTime, OptionScope $o): bool
    {
        $asOf = $this->aligner->alignedCaptureIndex($o->underlying, $o->series, $o->cadence, $barTime);
        if ($asOf === null) {
            return false; // no option structure knowable by this bar yet — no look-ahead
        }

        return $this->option->holds($cond, $o->underlying, $o->series, $o->cadence, $asOf);
    }

    /**
     * The evidence behind a condition — the observed values, not just the bool. Routes exactly like
     * holds() so the met/unmet answer is identical; only the Strategy Evaluation surface uses this.
     *
     * @param  array<string,mixed>  $cond
     * @param  array<string,mixed>  $bar
     */
    public function explain(array $cond, string $symbol, string $timeframe, int $i, array $bar, ?CarbonInterface $barTime = null, ?OptionScope $option = null): ConditionEvidence
    {
        return match ($cond['engine'] ?? 'price') {
            'price' => $this->price->explain($cond, $symbol, $timeframe, $i, $bar),
            'option' => $this->explainOption($cond, $barTime, $option),
            default => ConditionEvidence::noData('Unknown engine'),
        };
    }

    private function explainOption(array $cond, ?CarbonInterface $barTime, ?OptionScope $o): ConditionEvidence
    {
        if ($barTime === null || $o === null) {
            return ConditionEvidence::noData('No option scope on this strategy');
        }

        $asOf = $this->aligner->alignedCaptureIndex($o->underlying, $o->series, $o->cadence, $barTime);
        if ($asOf === null) {
            return ConditionEvidence::noData('No option capture aligned to this bar yet');
        }

        return $this->option->explain($cond, $o->underlying, $o->series, $o->cadence, $asOf);
    }
}
