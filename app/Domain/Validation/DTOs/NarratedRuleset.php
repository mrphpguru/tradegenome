<?php

namespace App\Domain\Validation\DTOs;

/**
 * A strategy ruleset rendered into plain, human-readable lines (Validation context, Strategy
 * Lab) — what the Definition tab shows so a trader understands what the strategy does without
 * reading DSL JSON. Purely presentational; derived from the parsed ruleset.
 */
final readonly class NarratedRuleset
{
    /**
     * @param  string[]  $indicators  e.g. "ema5 = EMA(close, 5)"
     * @param  string[]  $entryLines  one rendered condition per line
     * @param  string[]  $exitLines   e.g. "Stop: 2× ATR(atr14)"
     */
    public function __construct(
        public string $direction,
        public array $indicators,
        public string $entryMode,
        public array $entryLines,
        public array $exitLines,
    ) {}
}
