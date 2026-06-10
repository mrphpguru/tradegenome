<?php

namespace App\Domain\MarketData\DTOs;

use Carbon\CarbonImmutable;

/**
 * Compact option-chain readout for a cockpit card — the headline derivations from
 * the latest stored capture (PCR, max pain, expected range, buildup, support/
 * resistance from ΔOI), plus the capture time so staleness is visible. Built from
 * an OptionChainView; price-like fields can be restated in USD for ₹ commodities.
 */
final readonly class ChainSummary
{
    public function __construct(
        public ?float $pcrAtm,
        public ?float $pcrBand,
        public ?float $pcrFull,
        public int $bandSpan,
        public ?float $atmStrike,
        public ?float $maxPain,
        public ?float $expectedLow,
        public ?float $expectedHigh,
        public ?string $buildup,
        public ?float $supportStrike,
        public ?float $resistanceStrike,
        public CarbonImmutable $capturedAt,
    ) {}

    public static function fromView(OptionChainView $v): self
    {
        // Support/resistance only meaningful once there's a day-open to diff against.
        $support = null;
        $resistance = null;
        if ($v->referenceAt !== null) {
            $topPe = $v->topPeAdditions(1)->first();
            $topCe = $v->topCeAdditions(1)->first();
            $support = ($topPe && $topPe->peOiChange > 0) ? $topPe->strike : null;
            $resistance = ($topCe && $topCe->ceOiChange > 0) ? $topCe->strike : null;
        }

        return new self(
            pcrAtm: $v->pcrAtm,
            pcrBand: $v->pcrBand,
            pcrFull: $v->pcrFull,
            bandSpan: $v->bandSpan,
            atmStrike: $v->atmStrike,
            maxPain: $v->maxPain,
            expectedLow: $v->expectedLow,
            expectedHigh: $v->expectedHigh,
            buildup: $v->buildup?->label,
            supportStrike: $support,
            resistanceStrike: $resistance,
            capturedAt: $v->capturedAt,
        );
    }

    /** Restate the price-like fields in USD (ratios + buildup are currency-agnostic). */
    public function inUsd(float $rate): self
    {
        $conv = fn (?float $v) => $v !== null ? $v / $rate : null;

        return new self(
            pcrAtm: $this->pcrAtm,
            pcrBand: $this->pcrBand,
            pcrFull: $this->pcrFull,
            bandSpan: $this->bandSpan,
            atmStrike: $conv($this->atmStrike),
            maxPain: $conv($this->maxPain),
            expectedLow: $conv($this->expectedLow),
            expectedHigh: $conv($this->expectedHigh),
            buildup: $this->buildup,
            supportStrike: $conv($this->supportStrike),
            resistanceStrike: $conv($this->resistanceStrike),
            capturedAt: $this->capturedAt,
        );
    }
}
