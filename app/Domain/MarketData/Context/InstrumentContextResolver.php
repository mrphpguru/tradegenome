<?php

namespace App\Domain\MarketData\Context;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Time\MarketClock;
use Carbon\CarbonImmutable;

/**
 * The single authority for the expiry AND the capture a Market Detail surface reads. Every
 * chain-based read model (cockpit migration, Header, Liquidity, Option Structure, and anything
 * composed from them) resolves here and nowhere else — see docs/architecture/MARKET_CONTEXT.md.
 *
 * Default expiry = the NEAREST captured expiry (front) of the instrument's latest session at
 * $asOf. That is the same contract the daily baseline anchors, and where a weekly-options trader's
 * attention sits. An explicit $expiry overrides the default IFF it was actually captured that
 * session (so a stale/foreign expiry can never blank a card); otherwise it falls back to front.
 *
 * The resolver also pins the single capture the page reads (id + captured_at): the latest 'ok'
 * capture of the chosen expiry at/before $asOf, then any-status, then earliest. Every card reads
 * that one capture, so "one expiry, one capture" is a guarantee rather than a coincidence.
 *
 * Bound `scoped`, so within one request the resolution is memoized and every live call shares one
 * pinned "now" — the whole page therefore lands on the identical context deterministically, and the
 * ~dozen resolve() calls a full render makes collapse to one warehouse resolution per instrument.
 */
final class InstrumentContextResolver
{
    /** @var array<string, ?InstrumentContext> request-lived memo (this service is bound scoped) */
    private array $memo = [];

    public function __construct(private readonly MarketClock $clock) {}

    /**
     * $asOf omitted means "whatever instant this request is examining" — which the MarketClock
     * answers from the bound market context, NOT from the wall clock. That indirection is the
     * point: under a replay context this resolver pins the historical cursor automatically, and
     * with no context bound at all it throws rather than quietly resolving against today.
     */
    public function resolve(string $instrument, ?string $expiry = null, ?CarbonImmutable $asOf = null, ?string $timeframe = null): ?InstrumentContext
    {
        $instrument = strtoupper(trim($instrument));
        // Left in whatever timezone the caller/clock supplied. `captured_at` is stored UTC and
        // Carbon binds to a query in its OWN timezone, so converting here would shift every
        // comparison by the offset and silently select the wrong capture. The one place a session
        // date is needed converts to IST itself, below.
        $asOf ??= $this->clock->instant();

        // The chain resolution (expiry + capture) is memoized WITHOUT the timeframe, so it is shared
        // across every card regardless of which timeframe they read — the "one capture per page"
        // guarantee is untouched. The page timeframe (PD-1, chart-selected) is then attached to that
        // shared base, cheaply and without a second warehouse query.
        $key = $instrument.'|'.($expiry ?? '~front').'|'.$asOf->toIso8601String();

        $base = array_key_exists($key, $this->memo)
            ? $this->memo[$key]
            : $this->memo[$key] = $this->build($instrument, $expiry, $asOf);

        return $base !== null && $timeframe !== null ? $base->withTimeframe($timeframe) : $base;
    }

    private function build(string $instrument, ?string $expiry, CarbonImmutable $asOf): ?InstrumentContext
    {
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

        $capture = $this->pinCapture($instrument, $chosen, $asOf);

        return new InstrumentContext(
            instrument: $instrument,
            expiry: $chosen,
            tradeDate: $tradeDate,
            asOf: $asOf,
            captureId: $capture?->id,
            capturedAt: $capture?->captured_at !== null ? CarbonImmutable::parse($capture->captured_at) : null,
        );
    }

    /**
     * The one capture the page's chain cards read: latest 'ok' capture of $expiry at/before $asOf,
     * then latest of any status (so a session with only partial captures still resolves), then the
     * earliest (when $asOf precedes the first capture). One row, chosen once, shared by every card.
     */
    private function pinCapture(string $instrument, string $expiry, CarbonImmutable $asOf): ?OptionChainCapture
    {
        $base = fn () => OptionChainCapture::query()
            ->where('underlying', $instrument)->captureSourced()
            ->whereDate('expiry_date', $expiry);

        return $base()->where('status', 'ok')->where('captured_at', '<=', $asOf)->latest('captured_at')->first(['id', 'captured_at'])
            ?? $base()->where('captured_at', '<=', $asOf)->latest('captured_at')->first(['id', 'captured_at'])
            ?? $base()->oldest('captured_at')->first(['id', 'captured_at']);
    }
}
