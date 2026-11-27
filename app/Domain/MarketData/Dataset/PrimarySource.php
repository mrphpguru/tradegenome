<?php

namespace App\Domain\MarketData\Dataset;

/**
 * Which broker is the PRIMARY (canonical) source per data type — one owner of that answer (doc 18). Option chains: the
 * broker each underlying's scheduled capture run is pinned to (marketdata.capture.session_providers), so the dataset and
 * the scheduler can never disagree.
 */
final class PrimarySource
{
    public function bars(): string
    {
        return (string) config('marketdata.dataset.primary.bars', 'smartapi');
    }

    public function quotes(): string
    {
        return (string) config('marketdata.dataset.primary.quotes', 'smartapi');
    }

    public function chains(string $underlying): string
    {
        foreach ((array) config('marketdata.capture.underlyings', []) as $u) {
            if (($u['name'] ?? null) === $underlying) {
                return (string) (config('marketdata.capture.session_providers', [])[$u['session'] ?? ''] ?? 'kotak');
            }
        }

        return 'kotak';
    }
}
