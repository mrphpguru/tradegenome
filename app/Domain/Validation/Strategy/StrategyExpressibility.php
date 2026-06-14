<?php

namespace App\Domain\Validation\Strategy;

use App\Domain\Validation\DTOs\ExpressibilityResult;
use Throwable;

/**
 * Checks whether a strategy ruleset is expressible by the current Mode-A engine (Validation
 * context) — the static screen behind the Strategy Lab "runnable vs DSL gap" badge. Verifies
 * every indicator function exists, every operator parses, and every series reference resolves
 * to a declared indicator or an OHLCV field. Pure; no candles, no run.
 */
final class StrategyExpressibility
{
    /** The indicator functions the IndicatorEngine actually computes. */
    private const SUPPORTED_FNS = ['ema', 'sma', 'rsi', 'vwap', 'atr'];

    private const OHLCV = ['open', 'high', 'low', 'close', 'volume', 'time'];

    public function __construct(private readonly RulesetParser $parser) {}

    public function check(array $ruleset): ExpressibilityResult
    {
        try {
            $indicators = $this->parser->indicators($ruleset);
        } catch (Throwable $e) {
            return ExpressibilityResult::gap('Invalid indicators block');
        }

        $declared = [];
        foreach ($indicators as $spec) {
            if (! in_array($spec->fn, self::SUPPORTED_FNS, true)) {
                return ExpressibilityResult::gap("Unknown indicator '{$spec->fn}' ({$spec->name}) — not in the engine");
            }
            $declared[] = $spec->name;
        }

        $known = array_merge(self::OHLCV, $declared);

        try {
            $entry = $this->parser->entry($ruleset);
            $exit = $this->parser->exits($ruleset);
        } catch (Throwable $e) {
            return ExpressibilityResult::gap('Unsupported operator or malformed condition');
        }

        foreach ($this->refs($entry) as $ref) {
            if (! in_array($ref, $known, true)) {
                return ExpressibilityResult::gap("Entry references undefined series '{$ref}'");
            }
        }
        if ($exit->signal !== null) {
            foreach ($this->refs($exit->signal) as $ref) {
                if (! in_array($ref, $known, true)) {
                    return ExpressibilityResult::gap("Exit references undefined series '{$ref}'");
                }
            }
        }
        foreach ([$exit->stop, $exit->target] as $barrier) {
            if ($barrier?->atrRef !== null && ! in_array($barrier->atrRef, $known, true)) {
                return ExpressibilityResult::gap("Barrier references undefined series '{$barrier->atrRef}'");
            }
        }

        return ExpressibilityResult::ok();
    }

    /**
     * Collect every series name referenced in a condition tree.
     *
     * @return string[]
     */
    private function refs(ConditionGroup|Comparison|ConsecutiveCondition $node): array
    {
        if ($node instanceof ConditionGroup) {
            return array_merge(...array_map(fn ($c) => $this->refs($c), $node->children)) ?: [];
        }
        if ($node instanceof ConsecutiveCondition) {
            return $this->refs($node->condition);
        }

        return $node->rightRef !== null ? [$node->left, $node->rightRef] : [$node->left];
    }
}
