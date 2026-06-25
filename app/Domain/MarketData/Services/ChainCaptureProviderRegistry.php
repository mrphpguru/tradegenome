<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\ChainCaptureProvider;
use App\Domain\MarketData\Providers\KotakChainCaptureProvider;
use App\Domain\MarketData\Providers\SmartApiChainCaptureProvider;

/**
 * Resolves the priority-ordered list of chain-capture providers from config('brokerfeed.providers')
 * — the order the capture service fails over through (MSC-0 Layer A). Only implemented providers
 * are returned. Kotak is the always-present baseline; SmartAPI (A2) is the failover; A3 adds 'dhan'.
 */
class ChainCaptureProviderRegistry
{
    public function __construct(
        private readonly KotakChainCaptureProvider $kotak,
        private readonly SmartApiChainCaptureProvider $smartApi,
    ) {}

    /** @return list<ChainCaptureProvider> */
    public function ordered(): array
    {
        $map = ['kotakneo' => $this->kotak, 'smartapi' => $this->smartApi];   // A3: 'dhan' => …

        $ordered = array_values(array_filter(array_map(
            fn (string $key): ?ChainCaptureProvider => $map[$key] ?? null,
            array_map('strval', (array) config('brokerfeed.providers', [])),
        )));

        // Never silently no-op: until additional providers are implemented, an unrecognised or
        // empty configured list falls back to Kotak (the only live-quote source today), so
        // capture behaviour is unchanged regardless of how brokerfeed.providers is set.
        return $ordered !== [] ? $ordered : [$this->kotak];
    }
}
