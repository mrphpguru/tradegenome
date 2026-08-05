<?php

namespace App\Domain\MarketData\Acquisition\DTOs;

/**
 * Two irreconcilable claims about the same canonical instant.
 *
 * A conflict is NOT a duplicate. Identical observations of one instant are the same fact stated
 * twice and may collapse freely. A conflict is two different answers to "what did this instrument
 * do during this minute" — and there is no arithmetic that resolves it, only evidence. Recording
 * one and discarding the other without an approved precedence rule would fabricate certainty.
 */
final readonly class BarConflict
{
    public function __construct(
        public int $instrumentId,
        public string $granularity,
        public string $tsUtc,
        public string $field,
        public ?float $existing,
        public ?float $incoming,
    ) {}

    public function describe(): string
    {
        return sprintf('instrument=%d %s %s %s: stored=%s incoming=%s',
            $this->instrumentId, $this->granularity, $this->tsUtc, $this->field,
            $this->existing ?? 'null', $this->incoming ?? 'null');
    }
}
