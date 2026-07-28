<?php

namespace App\Domain\MarketData\ControlCenter;

use App\Domain\MarketData\MarketServices\StorageEstimator;
use Carbon\CarbonImmutable;

/**
 * One row of the control centre's entity table. One row is one TradeGenome entity — an Asset, a
 * Product or an Instrument — and NEVER one broker row: a provider is an attribute of the thing,
 * not a thing in its own right.
 */
final readonly class EntityRow
{
    /**
     * @param  array<int, object>  $providers
     * @param  array<string, mixed>  $facts
     */
    public function __construct(
        public string $grain,
        public int $id,
        public string $reference,
        public string $name,
        public string $asset,
        public string $kind,
        public string $venue,
        public int $instrumentCount,
        public array $providers,
        public array $facts,
        public ?int $estimatedRowsPerDay,
        public ?int $estimatedBytesPerDay,
        public ?ProductHealth $health,
        public ?CarbonImmutable $expiresOn = null,
        public ?int $productCount = null,
    ) {}

    /** Nothing is being collected — visually distinct from "collecting but unhealthy". */
    public function isDormant(): bool
    {
        return $this->facts === [] || ! collect($this->facts)->contains(
            fn ($fact) => is_array($fact) ? ($fact['enabled'] ?? false) : true
        );
    }

    /**
     * Compact fact glyphs for the collapsed row — the whole configuration legible at a glance,
     * one character per stream.
     *
     * @return array<int, array{label: string, enabled: bool, prospective: bool}>
     */
    public function glyphs(): array
    {
        $streams = ['bars' => 'B', 'quotes' => 'Q', 'depth' => 'D', 'open_interest' => 'OI', 'settlement' => 'S'];
        $glyphs = [];

        // Open interest and depth have no policy of their own: they arrive ON the quote response
        // (SmartAPI FULL mode), so a quotes policy collects all three. Showing OI as "off" while it
        // is landing every minute would be a lie of exactly the kind this page exists to end — so
        // they are lit by the quotes policy that actually carries them.
        $quotes = $this->facts['quotes'] ?? null;
        $carriedByQuotes = is_array($quotes) ? (bool) ($quotes['enabled'] ?? false) : false;

        foreach ($streams as $factType => $label) {
            $fact = $this->facts[$factType] ?? null;
            $own = is_array($fact) ? (bool) ($fact['enabled'] ?? false) : $fact !== null;

            $glyphs[] = [
                'label' => $label,
                'enabled' => $own || (in_array($factType, ['open_interest', 'depth'], true) && $carriedByQuotes),
                // OI and depth are non-backfillable wherever they are collected — the marker follows
                // the fact, not the policy that happens to carry it.
                'prospective' => is_array($fact)
                    ? (bool) ($fact['prospective'] ?? false)
                    : in_array($factType, ['open_interest', 'depth'], true),
            ];
        }

        return $glyphs;
    }

    public function rowsLabel(): string
    {
        return $this->estimatedRowsPerDay === null ? '—' : StorageEstimator::humanRows($this->estimatedRowsPerDay);
    }

    public function storageLabel(): string
    {
        return $this->estimatedBytesPerDay === null ? '—' : StorageEstimator::humanBytes($this->estimatedBytesPerDay);
    }

    /** Contracts roll. A series that is about to end silently is an operational surprise. */
    public function expiringSoon(?CarbonImmutable $asOf = null): bool
    {
        if ($this->expiresOn === null) {
            return false;
        }

        $asOf ??= CarbonImmutable::now();

        return $this->expiresOn->lte($asOf->addDays(3));
    }
}
