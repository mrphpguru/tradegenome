<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\ChainCaptureProvider;
use App\Domain\MarketData\Providers\FyersChainCaptureProvider;
use App\Domain\MarketData\Providers\KotakChainCaptureProvider;
use App\Domain\MarketData\Providers\SmartApiChainCaptureProvider;

/**
 * Resolves the priority-ordered list of chain-capture providers from config('brokerfeed.providers')
 * — the order the capture service fails over through (MSC-0 Layer A). Only implemented providers
 * are returned. Kotak is the always-present baseline; SmartAPI (A2) is the failover; Fyers (A3,
 * 2026-07-27) is registered but NOT in the default `brokerfeed.providers` list yet — its response
 * mapping is unverified against a live call (docs/api-work/05_INDIAN_GLOBAL_IDENTITY_PLANE.md §7B).
 * Add 'fyers' to BROKER_FEED_PROVIDERS once verified. Next: 'dhan'.
 */
class ChainCaptureProviderRegistry
{
    public function __construct(
        private readonly KotakChainCaptureProvider $kotak,
        private readonly SmartApiChainCaptureProvider $smartApi,
        private readonly FyersChainCaptureProvider $fyers,
    ) {}

    /** @return list<ChainCaptureProvider> */
    public function ordered(): array
    {
        $map = ['kotakneo' => $this->kotak, 'smartapi' => $this->smartApi, 'fyers' => $this->fyers];   // A3: 'dhan' => …

        $ordered = array_values(array_filter(array_map(
            fn (string $key): ?ChainCaptureProvider => $map[$key] ?? null,
            array_map('strval', (array) config('brokerfeed.providers', [])),
        )));

        // Never silently no-op: until additional providers are implemented, an unrecognised or
        // empty configured list falls back to Kotak (the only live-quote source today), so
        // capture behaviour is unchanged regardless of how brokerfeed.providers is set.
        return $ordered !== [] ? $ordered : [$this->kotak];
    }

    /**
     * The `source` values every implemented capture provider stamps onto its rows — the set a
     * reader must accept as "captured by us". Derived from the providers themselves, so adding a
     * provider (Fyers, Dhan) makes its rows visible to every reader with no edit: the alternative,
     * a literal ['kotak','smartapi'] in each query, silently hides a new provider's data the moment
     * it goes live (which is exactly what happened when Stage 1 moved MCX to SmartAPI).
     *
     * ALL implemented providers, not just the configured-active ones — a reader must still see
     * historical rows from a provider that has since been switched off.
     *
     * @return list<string>
     */
    public function sources(): array
    {
        return array_values(array_unique([
            $this->kotak->source(),
            $this->smartApi->source(),
            $this->fyers->source(),
        ]));
    }
}
