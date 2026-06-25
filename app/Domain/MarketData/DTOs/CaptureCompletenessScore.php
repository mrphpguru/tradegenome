<?php

namespace App\Domain\MarketData\DTOs;

/**
 * Derive-on-read completeness of one underlying's forward capture for one trading day
 * (MSC-0 Workstream 1). Compares the 5-min capture slots actually written against the
 * theoretical maximum for that session, plus the status mix, strike-depth floor, and
 * whether the immutable daily baseline was frozen. Nothing here is the *cause* of
 * health — it is the objective signal Gate 0 (capture continuity) is measured against.
 */
final readonly class CaptureCompletenessScore
{
    /** @param array{ok: int, partial: int, failed: int} $statusMix */
    public function __construct(
        public string $tradeDate,
        public string $underlying,
        public string $session,
        public int $expectedSlots,
        public int $actualSlots,
        public float $score,
        public array $statusMix,
        public ?int $legCountMin,
        public bool $baselinePresent,
        public bool $healthy,
    ) {}
}
