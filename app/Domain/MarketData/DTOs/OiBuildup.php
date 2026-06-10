<?php

namespace App\Domain\MarketData\DTOs;

/**
 * Underlying OI-buildup read, classified from the change in futures price × the
 * change in futures OI between two captures (typically latest vs day-open). The four
 * standard quadrants plus a flat case.
 */
final readonly class OiBuildup
{
    public function __construct(
        public string $label,
        public float $priceChange,
        public int $oiChange,
    ) {}

    public static function classify(float $priceChange, int $oiChange): self
    {
        $label = match (true) {
            $priceChange > 0 && $oiChange > 0 => 'Long buildup',
            $priceChange < 0 && $oiChange > 0 => 'Short buildup',
            $priceChange > 0 && $oiChange < 0 => 'Short covering',
            $priceChange < 0 && $oiChange < 0 => 'Long unwinding',
            default                           => 'Flat',
        };

        return new self($label, $priceChange, $oiChange);
    }
}
