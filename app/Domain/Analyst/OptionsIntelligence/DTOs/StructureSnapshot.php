<?php

namespace App\Domain\Analyst\OptionsIntelligence\DTOs;

use Carbon\CarbonImmutable;

/**
 * One minute of option-chain structure, folded to the few facts the Options Intelligence
 * Analyst reasons over: spot, ATM, and the ranked OI walls on each side. Derived on read from
 * a single OptionChainCapture's strikes — no storage.
 *
 * @phpstan-type Wall array{strike: float, oi: int}
 */
final class StructureSnapshot
{
    /**
     * @param  list<Wall>  $putWalls  strikes ranked by PE OI, highest first
     * @param  list<Wall>  $callWalls  strikes ranked by CE OI, highest first
     */
    public function __construct(
        public readonly CarbonImmutable $at,
        public readonly ?float $spot,
        public readonly ?float $atm,
        public readonly array $putWalls,
        public readonly array $callWalls,
        public readonly ?float $strikeStep = null,
    ) {}

    /** @return Wall|null the dominant put wall (highest PE OI) */
    public function putLeader(): ?array
    {
        return $this->putWalls[0] ?? null;
    }

    /** @return Wall|null the dominant call wall (highest CE OI) */
    public function callLeader(): ?array
    {
        return $this->callWalls[0] ?? null;
    }
}
