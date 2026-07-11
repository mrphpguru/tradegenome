<?php

namespace App\Domain\MarketData\CrossEngine;

/**
 * The observed evidence behind a single live condition check — the values a trader needs to see, not
 * just a checkmark. `status` (met|unmet|nodata) always equals what the backtester's `holds()` would
 * answer at the same bar (the explain path reuses the same predicate); `detail` is the human evidence
 * line ("Trend: down · need up", "Price 24,812 — nearest OB 24,900–24,960, 88 away"); `distance` is the
 * signed-magnitude gap to the trigger when one is meaningful (drives the "→ N to go" proximity chip).
 */
final readonly class ConditionEvidence
{
    public function __construct(
        public string $status,      // met | unmet | nodata
        public string $detail,
        public ?float $distance = null,
    ) {}

    public static function met(string $detail, ?float $distance = null): self
    {
        return new self('met', $detail, $distance);
    }

    public static function unmet(string $detail, ?float $distance = null): self
    {
        return new self('unmet', $detail, $distance);
    }

    public static function noData(string $detail): self
    {
        return new self('nodata', $detail);
    }

    /** Build met/unmet from an authoritative bool (kept identical to holds()), carrying the evidence. */
    public static function from(bool $met, string $detail, ?float $distance = null): self
    {
        return new self($met ? 'met' : 'unmet', $detail, $distance);
    }
}
