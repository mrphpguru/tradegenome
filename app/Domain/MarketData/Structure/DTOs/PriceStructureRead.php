<?php

namespace App\Domain\MarketData\Structure\DTOs;

/**
 * The Price Structure card's read model — exactly the twelve fields the Market Detail spec
 * reserves, nothing more. Every field is nullable: null means "no fact of that kind exists yet",
 * and the card renders its placeholder. Nothing here is ever fabricated.
 */
final readonly class PriceStructureRead
{
    /**
     * @param  array<string, ?string>  $trends  timeframe => 'Bullish'|'Bearish'|null
     */
    public function __construct(
        public array $trends,
        public ?string $latestSwing,
        public ?string $bos,
        public ?string $choch,
        public ?string $trendStrength,
        public ?int $activeFvg,
        public ?int $filledFvg,
        public ?int $activeOrderBlock,
        public ?int $mitigatedOrderBlock,
        public ?string $asOf,
        public bool $hasData,
        // PD-1 · TG-PS-001 · Price Position — the unconditional answer. `spot` is the current price
        // the two zones are measured against; either zone may be null (no open zone on that side).
        public ?string $spot = null,
        public ?ZonePositionMarker $nearestDemand = null,
        public ?ZonePositionMarker $nearestSupply = null,
    ) {}

    public static function empty(): self
    {
        return new self(
            trends: ['d1' => null, 'h4' => null, 'h1' => null, 'm15' => null],
            latestSwing: null, bos: null, choch: null, trendStrength: null,
            activeFvg: null, filledFvg: null, activeOrderBlock: null, mitigatedOrderBlock: null,
            asOf: null, hasData: false,
            spot: null, nearestDemand: null, nearestSupply: null,
        );
    }
}
