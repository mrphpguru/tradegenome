<?php

namespace App\Domain\MarketData\OptionStructure\DTOs;

/**
 * The Option Structure card's read model — exactly the ten fields the Market Detail spec reserves.
 * Every field is nullable: null means the engine has not produced that fact, and the card renders
 * its placeholder rather than a fabricated value.
 */
final readonly class OptionStructureRead
{
    public function __construct(
        public ?string $atmStrike,
        public ?string $maxPain,
        public ?string $pcr,
        public ?string $atmIv,
        public ?string $ivRank,
        public ?string $callWall,
        public ?string $putWall,
        public ?string $defenders,
        public ?string $oiMigration,
        public ?string $dealerBias,
        public ?string $expiry,   // the contract this reading is for, e.g. "28 Jul"
        public ?string $asOf,
        public bool $hasData,
    ) {}

    public static function empty(): self
    {
        return new self(null, null, null, null, null, null, null, null, null, null, null, null, false);
    }
}
