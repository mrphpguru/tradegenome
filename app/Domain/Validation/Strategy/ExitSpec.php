<?php

namespace App\Domain\Validation\Strategy;

/**
 * The parsed exit side of a strategy ruleset (Validation context, Mode A). Any combination of
 * four exit kinds, all optional: an opposing-`signal` condition tree, a `stop` barrier, a
 * `target` barrier, and a `time` limit in bars. The StrategyEvaluator checks them in a fixed
 * precedence (stop → target → signal → time) so a single bar resolves deterministically.
 */
final readonly class ExitSpec
{
    public function __construct(
        public ?ConditionGroup $signal = null,
        public ?BarrierSpec $stop = null,
        public ?BarrierSpec $target = null,
        public ?int $timeBars = null,
    ) {}

    /** Whether the strategy defines any exit at all — a ruleset with none never closes. */
    public function isEmpty(): bool
    {
        return $this->signal === null
            && $this->stop === null
            && $this->target === null
            && $this->timeBars === null;
    }
}
