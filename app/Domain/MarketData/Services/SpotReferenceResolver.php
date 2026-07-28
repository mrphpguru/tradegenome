<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\SpotQuoteStrategy;
use App\Domain\MarketData\DTOs\SpotReference;
use Illuminate\Support\Facades\Log;

/**
 * The single door for the cash/index spot level — the first of the platform's PROVIDER-INDEPENDENT
 * market facts.
 *
 * Why this exists (audit follow-up, 2026-07-28): spot was resolved independently inside every
 * chain-capture provider, against that provider's own symbology. Kotak's cash-index neosymbol is
 * wrong, so `getQuote` 502'd on every cycle and NIFTY, BANKNIFTY and SENSEX — the three indices
 * Kotak captures — persisted a NULL `spot_ref` all session, while the identical number was being
 * fetched successfully three rows away by SmartAPI. A spot is a property of the market, not of
 * whoever filled the option board, so one provider's symbology bug must not be able to blank it.
 *
 * The contract:
 *   - Priority order is config (`marketdata.spot.providers`), default smartapi → fyers → kotak.
 *   - A strategy that can't answer returns null; the resolver moves to the next one. Failure is
 *     never propagated — a spot lookup must never be able to fail an option-chain capture.
 *   - All providers failing degrades to null, exactly as before. Nothing is fabricated.
 *   - Segments with no cash market (MCX — commodities are future-only) short-circuit to null
 *     without calling anything, so a commodity capture costs zero spot calls.
 *   - The answer is memoized per (underlying, segment). NIFTY captures four expiries per cycle;
 *     before this that was four identical spot lookups, now it is one.
 *
 * Provenance is returned, not just the number: the supplying provider is persisted as
 * `option_chain_captures.spot_source`, so "who answered" is queryable rather than a log-scrape.
 *
 * Logging is deliberately quiet on the happy path — the primary answering is the normal case and
 * logging it every minute for nine underlyings is how laravel.log reached 17 MB in the first place.
 * Only fallbacks and total failures are logged, once per underlying per cycle (the memo guarantees
 * it).
 */
final class SpotReferenceResolver
{
    private const DEFAULT_ORDER = ['smartapi', 'fyers', 'kotak'];

    /** @var array<string, ?SpotReference> memo, one entry per (underlying, segment) per cycle */
    private array $memo = [];

    /** @param iterable<int, SpotQuoteStrategy> $strategies */
    public function __construct(private readonly iterable $strategies) {}

    /**
     * The spot for this underlying, from the highest-priority provider that can answer.
     * Null when no cash market exists (MCX) or every provider failed.
     */
    public function for(string $underlying, string $canonicalSegment): ?SpotReference
    {
        $key = $underlying.'|'.$canonicalSegment;

        return array_key_exists($key, $this->memo)
            ? $this->memo[$key]
            : $this->memo[$key] = $this->resolve($underlying, $canonicalSegment);
    }

    /**
     * Seed the memo with a spot a provider already holds, so the resolver stays the single door
     * without paying for a second call. Fyers's `/optionchain` returns spot in the same atomic
     * response as the strikes — re-fetching it here would be pure waste.
     */
    public function prime(string $underlying, string $canonicalSegment, float $spot, string $provider): void
    {
        if ($spot > 0) {
            $this->memo[$underlying.'|'.$canonicalSegment] = new SpotReference($spot, $provider);
        }
    }

    /** Drop the memo. The capture service calls this per cycle so a long-lived process can't serve a stale spot. */
    public function flush(): void
    {
        $this->memo = [];
    }

    private function resolve(string $underlying, string $canonicalSegment): ?SpotReference
    {
        $ordered = $this->ordered($canonicalSegment);
        if ($ordered === []) {
            return null;   // no cash market for this segment (MCX) — "no spot" is the right answer
        }

        $tried = [];
        foreach ($ordered as $strategy) {
            $spot = $strategy->spotFor($underlying, $canonicalSegment);

            if ($spot !== null) {
                if ($tried !== []) {
                    Log::warning('Spot resolved by fallback provider', [
                        'underlying' => $underlying,
                        'segment' => $canonicalSegment,
                        'resolved_by' => $strategy->provider(),
                        'failed_over' => $tried,
                    ]);
                }

                return new SpotReference($spot, $strategy->provider());
            }

            $tried[] = $strategy->provider();
        }

        Log::warning('Spot unavailable from every provider', [
            'underlying' => $underlying,
            'segment' => $canonicalSegment,
            'tried' => $tried,
        ]);

        return null;
    }

    /**
     * Configured priority order, filtered to the strategies that support this segment.
     *
     * @return list<SpotQuoteStrategy>
     */
    private function ordered(string $canonicalSegment): array
    {
        $byProvider = [];
        foreach ($this->strategies as $strategy) {
            $byProvider[$strategy->provider()] = $strategy;
        }

        $configured = array_map('strval', (array) config('marketdata.spot.providers', self::DEFAULT_ORDER));
        $configured = array_values(array_filter($configured));
        if ($configured === []) {
            $configured = self::DEFAULT_ORDER;
        }

        $ordered = [];
        foreach ($configured as $provider) {
            $strategy = $byProvider[$provider] ?? null;
            if ($strategy !== null && $strategy->supports($canonicalSegment)) {
                $ordered[] = $strategy;
            }
        }

        return $ordered;
    }
}
