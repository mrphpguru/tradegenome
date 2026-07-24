<?php

namespace App\Domain\MarketData\OptionStructure\DTOs;

/**
 * The raw numeric option-wall levels for one contract — the machine-readable siblings of the
 * formatted strings on {@see OptionStructureRead}. The card renders the strings; the chart's Option
 * Walls overlay draws these prices. Both come from the same context-scoped facts (same query, same
 * MarketContext), so the wall drawn on the chart is exactly the wall shown in the card.
 *
 * Every field is nullable: null means the engine has not produced that wall, and the overlay simply
 * omits the line rather than inventing a level.
 */
final readonly class OptionWallLevels
{
    public function __construct(
        public ?float $callWallPrice = null,
        public ?int $callWallOi = null,
        public ?string $callWallIntent = null,
        public ?float $putWallPrice = null,
        public ?int $putWallOi = null,
        public ?string $putWallIntent = null,
        public ?float $maxPainPrice = null,
    ) {}

    public static function empty(): self
    {
        return new self;
    }

    public function isEmpty(): bool
    {
        return $this->callWallPrice === null
            && $this->putWallPrice === null
            && $this->maxPainPrice === null;
    }
}
