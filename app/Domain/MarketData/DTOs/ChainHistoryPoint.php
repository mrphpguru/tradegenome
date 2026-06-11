<?php

namespace App\Domain\MarketData\DTOs;

/**
 * One trading day in the historical option-chain series (derived from that day's EOD
 * capture): price (front-future), ATM, PCR (full + ±band), max pain, and the OI
 * totals. The substrate for PCR/max-pain backtesting and the history UI.
 */
final readonly class ChainHistoryPoint
{
    public function __construct(
        public string $date,      // Y-m-d trading day
        public string $expiry,
        public ?float $futureRef,
        public ?float $atmStrike,
        public ?float $pcrFull,
        public ?float $pcrBand,
        public ?float $maxPain,
        public int $totalPeOi,
        public int $totalCeOi,
        public ?float $nextReturn = null, // realized % move to the next trading day's price
    ) {}

    public function withNextReturn(?float $nextReturn): self
    {
        return new self(
            $this->date, $this->expiry, $this->futureRef, $this->atmStrike,
            $this->pcrFull, $this->pcrBand, $this->maxPain, $this->totalPeOi,
            $this->totalCeOi, $nextReturn,
        );
    }

    /** Max pain relative to price, % — positive = pin sits above spot (upward pull). */
    public function maxPainGapPct(): ?float
    {
        if ($this->maxPain === null || ! $this->futureRef) {
            return null;
        }

        return round((($this->maxPain - $this->futureRef) / $this->futureRef) * 100, 2);
    }
}
