<?php

namespace App\Domain\Dataset\DTOs;

use App\Domain\Dataset\Enums\Granularity;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * A half-open-agnostic [from, to] request window at a given granularity (Dataset
 * Explorer context). Deliberately calendar-naive: turning a window into an
 * *expected* point count needs market-session knowledge and lives in the coverage
 * scanner (Phase 2), not here.
 */
final readonly class TimeWindow
{
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public Granularity $granularity,
    ) {
        if ($from->greaterThan($to)) {
            throw new InvalidArgumentException('TimeWindow `from` must not be after `to`.');
        }
    }

    public function contains(CarbonInterface $ts): bool
    {
        return $ts->greaterThanOrEqualTo($this->from) && $ts->lessThanOrEqualTo($this->to);
    }

    public function durationMinutes(): int
    {
        return (int) $this->from->diffInMinutes($this->to);
    }
}
