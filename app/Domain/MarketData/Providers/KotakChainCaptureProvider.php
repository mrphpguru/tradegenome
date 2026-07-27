<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\MarketData\Contracts\MarketQuoteProvider;

/**
 * Kotak Neo chain-capture provider (MSC-0 Layer A). Kotak instrument rows store the canonical
 * segment as their exchange (nse_fo / mcx_fo / bse_fo), so the segment mapping is identity and
 * captures keep `source = 'kotak'` — the value CaptureHealth / completeness queries depend on.
 */
final class KotakChainCaptureProvider extends AbstractChainCaptureProvider
{
    public function __construct(private readonly KotakQuoteProvider $quoteProvider) {}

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

    /** Kotak's cash-market segments hold the spot row; MCX has no cash segment (no spot exists). */
    protected function spotExchangeFor(string $canonicalSegment): ?string
    {
        return match ($canonicalSegment) {
            'nse_fo' => 'nse_cm',
            'bse_fo' => 'bse_cm',
            default => null,
        };
    }
}
