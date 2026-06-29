<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Domain\MarketData\Acquisition\Contracts\CandleAcquisition;

/**
 * Resolves the {@see CandleAcquisition} adapter for a provider key. The engine asks this registry
 * for the watch-set entry's provider and never names a provider itself — so adding SmartAPI / CSV /
 * Bhavcopy / vendor adapters is registration only, with no change to the orchestration engine.
 */
final class CandleAcquisitionRegistry
{
    /** @var array<string, CandleAcquisition> */
    private array $byProvider = [];

    /** @param iterable<CandleAcquisition> $adapters */
    public function __construct(iterable $adapters)
    {
        foreach ($adapters as $adapter) {
            $this->byProvider[$adapter->provider()] = $adapter;
        }
    }

    public function for(string $provider): ?CandleAcquisition
    {
        return $this->byProvider[$provider] ?? null;
    }

    /** @return string[] registered provider keys */
    public function providers(): array
    {
        return array_keys($this->byProvider);
    }
}
