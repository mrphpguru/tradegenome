<?php

namespace App\Domain\Validation\DTOs;

/**
 * Whether a live forward test has breached the trader's own pre-registered kill-switches
 * (the thesis FailureCriteria) — the decision trigger for pause/stop. Sample-size gated: a
 * breach on a handful of trades is noise, so `anyBreached` only fires once the sample is real.
 */
final readonly class KillSwitchStatus
{
    /** @param array<int,array{label:string,threshold:string,actual:string,breached:bool}> $switches */
    public function __construct(
        public bool $hasThesis,
        public bool $hasSnapshot,
        public bool $sufficientSample,
        public int $trades,
        public int $minTrades,
        public array $switches,
        public bool $anyBreached,
    ) {}

    public function isMonitored(): bool
    {
        return $this->hasThesis && $this->switches !== [];
    }
}
