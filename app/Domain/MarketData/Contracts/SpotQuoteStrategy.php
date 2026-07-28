<?php

namespace App\Domain\MarketData\Contracts;

/**
 * One provider's way of answering a single provider-INDEPENDENT question: "what is this
 * underlying's cash/index level right now?". The NIFTY spot is the same number whoever reports it,
 * so the answer belongs to the market, not to whichever provider happened to fill the option board
 * — see {@see \App\Domain\MarketData\Services\SpotReferenceResolver}.
 *
 * Implementations own their provider's symbology (how a canonical segment maps to a cash exchange,
 * which instrument row is the real index) — the knowledge that used to be duplicated across every
 * chain-capture provider and blanked NIFTY/BANKNIFTY/SENSEX spot when one provider's symbology was
 * wrong (audit F4 follow-up, 2026-07-28).
 */
interface SpotQuoteStrategy
{
    /** Provider tag stamped onto the capture + used in fallback logs ('smartapi', 'fyers', 'kotak'). */
    public function provider(): string;

    /**
     * Whether a cash/index instrument exists at all for this canonical segment. False for MCX —
     * commodities are future-only, so "no spot" is the correct answer, not a failure to report.
     */
    public function supports(string $canonicalSegment): bool;

    /**
     * The cash/index LTP, or null when this provider cannot answer (unresolved instrument, quote
     * error, non-positive price). Must never throw — the resolver treats null as "try the next
     * provider", and a spot lookup must never be able to fail an option-chain capture.
     */
    public function spotFor(string $underlying, string $canonicalSegment): ?float;
}
