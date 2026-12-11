<?php

namespace App\Domain\PublicLab\DTOs;

final readonly class LabStats
{
    public function __construct(
        public int $trades,
        public int $wins,
        public ?float $winPct,
        public ?float $netR,
        public ?float $netPts,
        public ?float $avgR,
        public ?int $worstLosingStreak,
        public bool $feesIncluded,
    ) {}

    public static function fromArray(?array $a): self
    {
        $a ??= [];
        $f = static fn ($v) => $v === null ? null : (float) $v;

        return new self(
            (int) ($a['trades'] ?? 0),
            (int) ($a['wins'] ?? 0),
            $f($a['win_pct'] ?? null),
            $f($a['net_r'] ?? null),
            $f($a['net_pts'] ?? null),
            $f($a['avg_r'] ?? null),
            isset($a['worst_losing_streak']) ? (int) $a['worst_losing_streak'] : null,
            (bool) ($a['fees_included'] ?? false),
        );
    }
}
