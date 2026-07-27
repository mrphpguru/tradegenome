<?php

namespace App\Domain\MarketData\Providers;

use App\Domain\MarketData\Contracts\MarketQuoteProvider;

/**
 * SmartAPI chain-capture provider (MSC-0 Layer A · A2) — the failover source when Kotak is down.
 * SmartAPI instrument rows store the SmartAPI exchange (NFO/MCX/BFO…), so the canonical capture
 * segment is mapped before resolving legs; the persisted capture still carries the canonical
 * segment with `source = 'smartapi'`. OI is exchange-sourced, so it stays continuous with a
 * Kotak-filled series — only the provenance tag changes.
 */
final class SmartApiChainCaptureProvider extends AbstractChainCaptureProvider
{
    /** Canonical capture segment → SmartAPI exchange (how ScripMasterImporter stores them). */
    private const EXCHANGE_MAP = [
        'nse_fo' => 'NFO', 'mcx_fo' => 'MCX', 'bse_fo' => 'BFO', 'nse' => 'NSE', 'bse' => 'BSE',
    ];

    public function __construct(private readonly SmartApiQuoteProvider $quoteProvider) {}

    public function source(): string
    {
        return 'smartapi';
    }

    protected function quotes(): MarketQuoteProvider
    {
        return $this->quoteProvider;
    }

    protected function exchangeFor(string $canonicalSegment): string
    {
        return self::EXCHANGE_MAP[$canonicalSegment] ?? strtoupper($canonicalSegment);
    }

    /** SmartAPI's spot/index rows live on the cash exchange (NSE/BSE); MCX has no spot. */
    protected function spotExchangeFor(string $canonicalSegment): ?string
    {
        return match ($canonicalSegment) {
            'nse_fo' => 'NSE',
            'bse_fo' => 'BSE',
            default => null,
        };
    }

    /**
     * SmartAPI keeps a second, non-charting placeholder row per index (instrument_type NULL) —
     * only the AMXIDX row is the real spot instrument (InstrumentResolver::INDEX_TYPE).
     */
    protected function spotInstrumentType(): ?string
    {
        return 'AMXIDX';
    }
}
