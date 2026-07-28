<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\Services\SpotReferenceResolver;

/**
 * Kotak Neo chain-capture provider (MSC-0 Layer A). Kotak instrument rows store the canonical
 * segment as their exchange (nse_fo / mcx_fo / bse_fo), so the segment mapping is identity and
 * captures keep `source = 'kotak'` — the value CaptureHealth / completeness queries depend on.
 */
final class KotakChainCaptureProvider extends AbstractChainCaptureProvider
{
    public function __construct(
        private readonly KotakQuoteProvider $quoteProvider,
        private readonly SpotReferenceResolver $spot,
    ) {}

    public function source(): string
    {
        return 'kotak';
    }

    protected function quotes(): MarketQuoteProvider
    {
        return $this->quoteProvider;
    }

    protected function exchangeFor(string $canonicalSegment): string
    {
        return $canonicalSegment;
    }

    protected function spotResolver(): SpotReferenceResolver
    {
        return $this->spot;
    }
}
