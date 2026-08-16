<?php

namespace App\Domain\MarketData\Header\Query;

use App\Domain\MarketData\Context\InstrumentContextResolver;
use App\Domain\MarketData\Header\DTOs\MarketHeaderRead;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use App\Domain\MarketData\Services\MarketSession;
use Carbon\CarbonImmutable;

/**
 * Read model for the Market Detail header. Derive-on-read, no storage. Reuses the shared services
 * rather than querying independently: InstrumentContextResolver for the instrument + front expiry (so
 * the price names the same contract every other card reads — see docs/market/MARKET_CONTEXT.md),
 * and MarketSession for open/closed. Price and change come from the latest and opening captures of
 * that expiry — a couple of indexed row reads, cheap enough to poll.
 */
final class MarketHeaderReadModel
{
    /** A capture younger than this while the market is open reads as live. */
    private const LIVE_MAX_AGE_SECONDS = 180;

    public function __construct(
        private readonly InstrumentContextResolver $context,
        private readonly MarketSession $session,
    ) {}

    public function for(string $symbol): MarketHeaderRead
    {
        $ctx = $this->context->resolve($symbol);
        if ($ctx === null) {
            return MarketHeaderRead::empty(strtoupper(trim($symbol)));
        }

        // The one capture the context pinned — the same row Option Structure and Liquidity read.
        $current = $ctx->captureId !== null
            ? OptionChainCapture::query()->whereKey($ctx->captureId)->first(['future_ref', 'captured_at'])
            : null;

        if ($current === null || $current->future_ref === null) {
            return MarketHeaderRead::empty($ctx->instrument);
        }

        $price = (float) $current->future_ref;
        $asOf = CarbonImmutable::parse($current->captured_at);

        [$change, $pct] = $this->changeVsOpen($ctx->instrument, $ctx->tradeDate, $price);

        $marketOpen = $this->session->isOpen($this->sessionKey($ctx->instrument));

        return new MarketHeaderRead(
            symbol: $ctx->instrument,
            price: round($price, 2),
            change: $change,
            pctChange: $pct,
            exchange: $this->exchange($ctx->instrument),
            expiryLabel: CarbonImmutable::parse($ctx->expiry)->format('d M'),
            asOf: $asOf,
            marketOpen: $marketOpen,
            isLive: $marketOpen && $asOf->diffInSeconds(CarbonImmutable::now()) <= self::LIVE_MAX_AGE_SECONDS,
            hasData: true,
        );
    }

    /**
     * Change vs the opening capture of the SAME expiry (future-vs-future, no spot/future basis
     * error). Null before a baseline is frozen — the header shows the price without a delta.
     *
     * @return array{0: ?float, 1: ?float}
     */
    private function changeVsOpen(string $instrument, string $tradeDate, float $price): array
    {
        $baseline = OptionChainDailyBaseline::with('capture:id,future_ref')
            ->where('instrument', $instrument)
            ->whereDate('trade_date', $tradeDate)
            ->first();

        $open = $baseline?->capture?->future_ref;
        if ($open === null || (float) $open === 0.0) {
            return [null, null];
        }

        $open = (float) $open;

        return [round($price - $open, 2), round(($price - $open) / $open * 100, 2)];
    }

    /** NSE | BSE | MCX, from the capture config's option segment (nse_fo → NSE). */
    private function exchange(string $instrument): ?string
    {
        $spec = collect(config('marketdata.capture.underlyings', []))->firstWhere('name', $instrument);
        $segment = $spec['opt'] ?? null;

        return $segment !== null ? strtoupper(explode('_', $segment)[0]) : null;
    }

    private function sessionKey(string $instrument): string
    {
        $spec = collect(config('marketdata.capture.underlyings', []))->firstWhere('name', $instrument);

        return $spec['session'] ?? 'nse';
    }
}
