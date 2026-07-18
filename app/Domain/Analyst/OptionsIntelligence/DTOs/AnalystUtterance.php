<?php

namespace App\Domain\Analyst\OptionsIntelligence\DTOs;

use Carbon\CarbonImmutable;

/**
 * One thing the Options Intelligence Analyst said, at the minute it cleared the salience bar.
 * Descriptive only — a fact plus the numbers behind it. Never a bias, signal, or instruction
 * (firm constitution: never predict, never advise).
 */
final class AnalystUtterance
{
    /**
     * @param  string  $event  stable slug: put_wall_change | call_wall_change | atm_shift | spot_cross_put | spot_cross_call
     * @param  list<string>  $evidence  the raw facts behind the sentence
     */
    public function __construct(
        public readonly CarbonImmutable $at,
        public readonly string $event,
        public readonly string $sentence,
        public readonly array $evidence,
    ) {}
}
