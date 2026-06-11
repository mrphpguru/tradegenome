<?php

namespace App\Domain\MarketData\DTOs;

use Carbon\CarbonImmutable;

/**
 * Structured commentary over an OI-migration view (MD-3 Phase 2) — not a text blob,
 * so the UI can render it in multiple formats. Every line is evidence-derived from
 * the migration engine; opportunities/risks are observations, never trade calls.
 * `confidence` reflects signal agreement/strength so weak reads can be filtered.
 */
final readonly class CommentaryResult
{
    /**
     * @param  array<int, string>  $bullets
     * @param  array<int, string>  $opportunities
     * @param  array<int, string>  $risks
     */
    public function __construct(
        public string $headline,
        public string $summary,
        public array $bullets,
        public array $opportunities,
        public array $risks,
        public int $confidence,
        public string $marketStructure,
        public CarbonImmutable $generatedAt,
    ) {}
}
