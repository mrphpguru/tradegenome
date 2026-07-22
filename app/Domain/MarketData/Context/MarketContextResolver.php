<?php

namespace App\Domain\MarketData\Context;

use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;

/**
 * The single authority for the expiry a Market Detail surface reads. Every chain-based read model
 * (cockpit migration, Liquidity, Option Structure, and anything composed from them) resolves its
 * expiry here and nowhere else — see docs/market/MARKET_CONTEXT.md.
 *
 * Default expiry = the NEAREST captured expiry (front) of the instrument's latest session at
 * $asOf. That is the same contract the daily baseline anchors, and it is where a weekly-options
 * trader's attention sits. An explicit $expiry overrides the default IFF it was actually captured
 * that session (so a stale/foreign expiry can never blank a card); otherwise it falls back to
 * front. The resolution is pure over the warehouse — deterministic, instrument-agnostic, and it
 * works for any instrument added later without new code.
 */
final class MarketContextResolver
{
    public function resolve(string $instrument, ?string $expiry = null, ?CarbonImmutable $asOf = null): ?MarketContext
    {
        $instrument = strtoupper(trim($instrument));
        $asOf ??= CarbonImmutable::now('Asia/Kolkata');

        // The session = the latest captured minute at/before $asOf. Deriving it from the warehouse
        // (not the wall clock) keeps the context honest off-hours and on holidays.
        $latest = OptionChainCapture::query()
            ->where('underlying', $instrument)->captureSourced()
            ->where('captured_at', '<=', $asOf)
            ->latest('captured_at')
            ->first(['captured_at']);

        if ($latest === null) {
            // $asOf precedes every capture (a point-in-time caller earlier than the first snapshot).
            // Fall back to the earliest session so the context is still coherent instead of null.
            $latest = OptionChainCapture::query()
                ->where('underlying', $instrument)->captureSourced()
                ->oldest('captured_at')
                ->first(['captured_at']);
        }

        if ($latest === null) {
            return null;
        }

        $tradeDate = CarbonImmutable::parse($latest->captured_at)->timezone('Asia/Kolkata')->toDateString();

        // Expiries actually captured that session, nearest first. The default is the front.
        $expiries = OptionChainCapture::query()
            ->where('underlying', $instrument)->captureSourced()
            ->whereDate('captured_at', $tradeDate)
            ->distinct()
            ->orderBy('expiry_date')
            ->pluck('expiry_date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString());

        if ($expiries->isEmpty()) {
            return null;
        }

        $chosen = ($expiry !== null && $expiries->contains($expiry)) ? $expiry : $expiries->first();

        return new MarketContext($instrument, $chosen, $tradeDate, $asOf);
    }
}
