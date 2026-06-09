<?php

namespace App\Domain\MarketData\DTOs;

/**
 * Per-strike-band Put/Call OI ratios around the at-the-money strike, for one
 * underlying + nearest expiry. "Upper" spans ATM→ATM+5 strikes, "lower" spans
 * ATM−5→ATM (cumulative ΣPE_OI ÷ ΣCE_OI over each band). atmStrike is the strike
 * nearest the reference price. Null ratios mean a band carried zero call OI
 * (ratio undefined) — surfaced as "—", never as 0.
 */
final readonly class PcrBands
{
    public function __construct(
        public float $atmStrike,
        public ?string $expiry,
        public ?float $pcrAtm,
        public ?float $pcrUpper,
        public ?float $pcrLower,
        public int $strikeCount,
    ) {}

    public static function empty(): self
    {
        return new self(0.0, null, null, null, null, 0);
    }

    public function hasData(): bool
    {
        return $this->strikeCount > 0;
    }
}
