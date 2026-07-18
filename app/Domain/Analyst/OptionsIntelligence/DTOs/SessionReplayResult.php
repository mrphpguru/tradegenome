<?php

namespace App\Domain\Analyst\OptionsIntelligence\DTOs;

use Carbon\CarbonImmutable;

/**
 * The Options Intelligence Analyst's account of one session: what it observed, and the few
 * moments it judged worth speaking. Silence is the point — spokenCount is expected to be small
 * relative to minutesObserved.
 */
final class SessionReplayResult
{
    /**
     * @param  list<AnalystUtterance>  $utterances  chronological, only the minutes it spoke
     */
    public function __construct(
        public readonly string $underlying,
        public readonly string $date,
        public readonly int $minutesObserved,
        public readonly ?CarbonImmutable $firstAt,
        public readonly ?CarbonImmutable $lastAt,
        public readonly array $utterances,
        public readonly ?string $expiry = null,
        public readonly ?CurrentStructure $current = null,
    ) {}

    public function spokenCount(): int
    {
        return count($this->utterances);
    }

    /** Minutes it watched without saying anything — the cognitive-load win, made visible. */
    public function silentMinutes(): int
    {
        return max(0, $this->minutesObserved - $this->spokenCount());
    }
}
