<?php

namespace App\Domain\Analyst\OptionsIntelligence\DTOs;

use Carbon\CarbonImmutable;

/**
 * The "where are we right now" projection of one session — the glance the redesigned analyst page
 * leads with, derived on read from the session's snapshots + utterances (no storage). Answers the
 * only question a trader opens the page with: where is spot in the box, what's holding it, which way
 * the structure is leaning, and what changed. Purely descriptive — it reports structure, never a
 * bias, signal, probability, or grade.
 *
 * @phpstan-type Wall array{strike: float, oi: int}
 * @phpstan-type LeaderRun array{strike: float, from: CarbonImmutable, to: CarbonImmutable}
 * @phpstan-type MapRow array{kind: string, strike: float, oi: int|null, topPct: float, lenPct: float, isLeader: bool, label: string}
 */
final class CurrentStructure
{
    /**
     * @param  Wall|null  $support  dominant put wall (highest PE OI) — the floor
     * @param  Wall|null  $resistance  dominant call wall (highest CE OI) — the ceiling
     * @param  array{support: int, resistance: int, atm: int, breaks: int}  $counters
     * @param  list<LeaderRun>  $putLeadership  collapsed put-leader runs, oldest→newest
     * @param  list<LeaderRun>  $callLeadership  collapsed call-leader runs, oldest→newest
     * @param  list<MapRow>  $mapRows  to-scale rows for the structure ladder (top→bottom by strike)
     */
    public function __construct(
        public readonly CarbonImmutable $asOf,
        public readonly ?float $spot,
        public readonly ?float $atm,
        public readonly ?array $support,
        public readonly ?array $resistance,
        public readonly ?int $supportDistance,
        public readonly ?int $resistanceDistance,
        public readonly ?float $supportMultiple,
        public readonly ?float $resistanceMultiple,
        public readonly ?float $positionPct,
        public readonly ?int $rangeWidth,
        public readonly string $ceilingTrend,
        public readonly string $floorTrend,
        public readonly ?float $ceilingFrom,
        public readonly ?float $floorFrom,
        public readonly int $supportAgeMinutes,
        public readonly int $resistanceAgeMinutes,
        public readonly array $counters,
        public readonly array $putLeadership,
        public readonly array $callLeadership,
        public readonly ?string $broke,
        public readonly string $take,
        public readonly array $mapRows,
    ) {}

    public function hasRange(): bool
    {
        return $this->support !== null && $this->resistance !== null;
    }
}
