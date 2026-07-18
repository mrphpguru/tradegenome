<?php

namespace App\Domain\Analyst\OptionsIntelligence\DTOs;

/**
 * One strike's journey through the migration window: its current standing, how it changed from the
 * window's open, and its per-checkpoint OI/rank so the heatmap row and drill-down can be drawn.
 * All display strings are precomputed on read — the blade stays presentational.
 */
final class OiMigrationRow
{
    /**
     * @param  list<array{v: ?float, label: string, lead: bool, alpha: float, hot: bool}>  $cells  one heat cell per checkpoint
     * @param  list<?float>  $oiN  OI (in lakh) at each checkpoint, null where the strike was absent
     * @param  list<?int>  $ranks  true rank at each checkpoint, null where absent
     */
    public function __construct(
        public readonly ?int $rank,
        public readonly string $rankDisplay,
        public readonly string $strike,
        public readonly string $oi,
        public readonly string $doi,
        public readonly string $dcls,       // g | r | n | flat
        public readonly ?int $rankFrom,
        public readonly string $drankKind,  // up | down | new | flat
        public readonly ?int $drankN,
        public readonly string $since,
        public readonly bool $sinceFresh,
        public readonly ?string $tag,
        public readonly string $distance,     // strike − future price, signed points (e.g. "+120")
        public readonly string $distanceSteps, // in strike steps (e.g. "2 ↑", "ATM")
        public readonly bool $nearMoney,       // within ~1 strike step of the future price
        public readonly string $rankHeld,      // how long the current rank has held (e.g. "22m")        // dest | left | new | null
        public readonly array $cells,
        public readonly array $oiN,
        public readonly array $ranks,
        public readonly string $lead,
        public readonly string $infer,
    ) {}
}
