<?php

namespace App\Domain\MarketData\DTOs;

use Carbon\CarbonImmutable;

/**
 * MK-1 Instrument Cockpit read model (Simple-view MVP). Assembled read-only; ordered
 * User → Market (§1a): the Match comes first, the market (GPS, setups) below. `mode`
 * is LIVE while the instrument's session is open, CLOSED after — DEBRIEF is a later
 * phase, so CLOSED currently renders the same Simple sections.
 */
final readonly class InstrumentCockpitView
{
    /**
     * @param array<int, CockpitSetup> $setups
     * @param array<int, CockpitChainRow> $chain  focused ±N strikes; Pro-only, empty when no capture
     */
    public function __construct(
        public string $symbol,
        public string $mode,
        public bool $marketOpen,
        public MarketMatchScore $match,
        public ?CockpitGps $gps,
        public array $setups,
        public CarbonImmutable $asOf,
        public array $chain = [],
    ) {}
}
