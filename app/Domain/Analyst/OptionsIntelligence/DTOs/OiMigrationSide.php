<?php

namespace App\Domain\Analyst\OptionsIntelligence\DTOs;

/**
 * One side (calls or puts) of the capital-migration view: the top-5 strikes that mattered across
 * the window, the summary that answers "where did writers move money" before the heatmap is read,
 * and the heat-normalisation ceiling.
 */
final class OiMigrationSide
{
    /**
     * @param  array{
     *     build: ?array{strike: string, delta: string},
     *     unwind: ?array{strike: string, delta: string},
     *     dest: ?array{strike: string, note: string},
     *     move: ?array{from: string, to: string},
     *     speed: array{label: string, level: int, note: string}
     * }  $summary
     * @param  list<OiMigrationRow>  $rows
     */
    public function __construct(
        public readonly string $sideLabel,   // Calls | Puts
        public readonly string $sideCode,    // CE | PE
        public readonly float $max,          // highest OI (lakh) in the grid — heat ceiling
        public readonly array $summary,
        public readonly array $rows,
    ) {}
}
