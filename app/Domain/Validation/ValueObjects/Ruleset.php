<?php

namespace App\Domain\Validation\ValueObjects;

use App\Domain\Validation\Enums\ExitKind;

/**
 * A codified strategy (Mode A) — entry conditions, exit rules, and risk (Validation
 * context). Pure data + trivial inspection; the StrategyEvaluator turns it into signals.
 */
final readonly class Ruleset
{
    /**
     * @param  Condition[]  $entries
     * @param  ExitRule[]  $exits
     */
    public function __construct(
        public array $entries,
        public array $exits,
        public RiskModel $risk,
    ) {}

    /** Whether the ruleset defines a stop — drives the R-vs-percent metric basis. */
    public function hasStop(): bool
    {
        foreach ($this->exits as $exit) {
            if ($exit->kind === ExitKind::Stop) {
                return true;
            }
        }

        return false;
    }
}
