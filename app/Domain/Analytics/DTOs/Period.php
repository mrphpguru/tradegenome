<?php

namespace App\Domain\Analytics\DTOs;

use App\Domain\Analytics\Enums\PeriodGranularity;
use Carbon\CarbonImmutable;

/**
 * Half-open time window [start, end) anchored in the user's timezone.
 *
 * `start` is inclusive, `end` is exclusive — this matches Carbon's
 * `between($start, $end, false)` semantics and avoids double-counting
 * rows that fall exactly on a boundary.
 *
 * Period boundaries are computed in the trader's local timezone; the
 * underlying DB always stores UTC. Translation happens in the query
 * layer, never in metric calculators.
 */
final readonly class Period
{
    public function __construct(
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        public PeriodGranularity $granularity,
        public string $label,
    ) {
    }

    public function contains(CarbonImmutable $instant): bool
    {
        return $instant->gte($this->start) && $instant->lt($this->end);
    }

    public function durationSeconds(): int
    {
        return $this->end->diffInSeconds($this->start, absolute: true);
    }
}
