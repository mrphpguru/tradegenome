<?php

namespace App\Domain\Dataset\DTOs;

use Carbon\CarbonImmutable;

/**
 * How complete a dataset is over a window (Dataset Explorer context). Computed by the
 * coverage scanner (Phase 2); the DTO is declared in Phase 1 so the gateway's
 * coverage()/has() surface is fully typed. `regimeSessions` ties coverage to
 * validation-readiness via the 4D RegimeClassifier (sessions per regime).
 */
final readonly class DatasetCoverage
{
    /**
     * @param  TimeWindow[]  $gaps
     * @param  array<string, int>  $regimeSessions  regime label => session count
     */
    public function __construct(
        public ?CarbonImmutable $start,
        public ?CarbonImmutable $end,
        public int $expectedPoints,
        public int $actualPoints,
        public float $completeness,
        public array $gaps = [],
        public array $regimeSessions = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->actualPoints === 0;
    }
}
