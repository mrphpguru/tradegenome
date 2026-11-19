<?php

namespace App\Domain\Account\DTOs;

/** The account's money beside the trades that moved it (ACC-1 §6): month by month and by setup. */
final readonly class AccountJourney
{
    /**
     * @param  array<string, JourneyMonth>  $months  keyed Y-m
     * @param  list<JourneySetup>  $setups
     */
    public function __construct(
        public array $months,
        public array $setups,
        public int $totalTrades,
        public int $untagged,
        public int $minSample,
    ) {}
}
