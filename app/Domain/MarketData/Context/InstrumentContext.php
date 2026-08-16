<?php

namespace App\Domain\MarketData\Context;

use Carbon\CarbonImmutable;

/**
 * The resolved market context every Market Detail read model shares for one request: which
 * instrument, which expiry, which session, as of when. It is produced only by
 * {@see InstrumentContextResolver} — read models never assemble one themselves, and never pick an
 * expiry on their own. See docs/market/MARKET_CONTEXT.md for the rule and why it exists (four
 * expiries are captured per cycle; letting each card choose independently made the cockpit, the
 * Liquidity card and the Option Structure card show different contracts on the same page).
 */
final readonly class InstrumentContext
{
    public function __construct(
        public string $instrument,   // resolved, upper-cased underlying
        public string $expiry,       // Y-m-d — the one expiry the whole page reads
        public string $tradeDate,    // Y-m-d, IST session date the context is anchored on
        public CarbonImmutable $asOf, // the moment the context was resolved as of
        // The ONE capture every chain-based card on the page reads: same id, same instant. Pinned
        // by the resolver (latest 'ok' capture of $expiry at/before $asOf, then any-status, then
        // earliest) so Header, Option Structure and Liquidity can never land on different rows. Null
        // only when the expiry has no capture at all — cards then show their placeholder.
        public ?int $captureId = null,
        public ?CarbonImmutable $capturedAt = null,
        // PD-1 (Page Timeframe, 2026-07-25): the ONE timeframe the page's candle/structure cards read,
        // selected on the chart. Orthogonal to the chain expiry/capture above — chain cards ignore it,
        // candle/structure cards (Price Structure, Chart) bind their execution fields to it. Default
        // is the decision timeframe; the chart's selection overrides it for the whole page.
        public string $timeframe = 'm15',
    ) {}

    /** Same instrument/expiry/capture, a different page timeframe. Cheap — no re-resolution. */
    public function withTimeframe(string $timeframe): self
    {
        return $timeframe === $this->timeframe
            ? $this
            : new self($this->instrument, $this->expiry, $this->tradeDate, $this->asOf, $this->captureId, $this->capturedAt, $timeframe);
    }
}
