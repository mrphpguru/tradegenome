<?php

namespace App\Domain\Forex\Services;

use App\Domain\Forex\Contracts\ForexCandleProvider;
use RuntimeException;

/**
 * Resolves a {@see ForexCandleProvider} by key — the forex analogue of
 * {@see \App\Domain\MarketData\Acquisition\Services\CandleAcquisitionRegistry}. The sync engine
 * asks this registry for a provider and never names one itself, so adding TwelveData / Yahoo /
 * vendor adapters is registration only (one line in DomainServiceProvider).
 */
final class ForexProviderRegistry
{
    /** @var array<string, ForexCandleProvider> */
    private array $byProvider = [];

    /** @param iterable<ForexCandleProvider> $providers */
    public function __construct(iterable $providers)
    {
        foreach ($providers as $provider) {
            $this->byProvider[$provider->provider()] = $provider;
        }
    }

    public function for(string $provider): ?ForexCandleProvider
    {
        return $this->byProvider[$provider] ?? null;
    }

    /** The configured default provider (config('forex.provider')); throws if it isn't registered. */
    public function default(): ForexCandleProvider
    {
        $key = (string) config('forex.provider', 'twelvedata');

        return $this->byProvider[$key]
            ?? throw new RuntimeException("Forex provider [{$key}] is not registered.");
    }

    /** @return string[] registered provider keys */
    public function providers(): array
    {
        return array_keys($this->byProvider);
    }
}
