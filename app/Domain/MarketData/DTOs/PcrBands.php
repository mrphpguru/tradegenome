<?php

namespace App\Domain\MarketData\DTOs;

/**
 * Put/Call OI ratios for one underlying + nearest expiry:
 *  - `pcrAtm`  = PE_OI ÷ CE_OI at the single ATM strike (nearest the reference price).
 *  - `pcrBand` = Σ PE_OI ÷ Σ CE_OI across the whole ATM−5 … ATM+5 window (11 strikes).
 * `bandPeOi` / `bandCeOi` are the window totals behind `pcrBand`. Null ratios mean
 * zero call OI (ratio undefined) — surfaced as "—", never 0.
 */
final readonly class PcrBands
{
    public function __construct(
        public float $atmStrike,
        public ?string $expiry,
        public ?float $pcrAtm,
        public ?float $pcrBand,
        public float $bandPeOi,
        public float $bandCeOi,
        public int $strikeCount,
    ) {}

    public static function empty(): self
    {
        return new self(0.0, null, null, null, 0.0, 0.0, 0);
    }

    public function hasData(): bool
    {
        return $this->strikeCount > 0;
    }
}
