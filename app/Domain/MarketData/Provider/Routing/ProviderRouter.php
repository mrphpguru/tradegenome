<?php

namespace App\Domain\MarketData\Provider\Routing;

use App\Domain\MarketData\Provider\Limits\ProviderUsage;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Contracts\CandleAcquisition;
use App\Domain\MarketData\Acquisition\Services\CandleAcquisitionRegistry;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Provider\Health\ProviderHealthRecorder;
use App\Domain\MarketData\Provider\Limits\ProviderLimitRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Picks which source serves a request, tries it, and falls back in order.
 *
 * Deliberately simple: precedence order, first eligible wins, next on failure. No scoring, no load
 * distribution, no quota forecasting — those need capacity figures that mostly do not exist yet,
 * and a weighting built on unknowns would be arithmetic dressed as judgement.
 *
 * Its real job is the RECORD. A fallback that nobody sees is indistinguishable from a healthy
 * primary, so every decision reports who was intended, who served, and why they differ.
 *
 * Provider-neutral by construction: eligibility is asked of declared capabilities, the adapter's
 * own mapping check, and the adapter's optional availability signal. The router names no provider
 * and contains no branch on one.
 */
final class ProviderRouter
{
    public function __construct(
        private readonly CandleAcquisitionRegistry $adapters,
        private readonly ProviderLimitRegistry $limits,
        private readonly ProviderHealthRecorder $health,
        ?ProviderUsage $usage = null,
    ) {
        // Laravel's container passes the null default for an optional argument instead of building the class (23 Nov:
        // the budget guard was silently off), so the counter is created here when none is given.
        $this->usage = $usage ?? new ProviderUsage;
    }

    private readonly ProviderUsage $usage;

    /**
     * Fetch candles from the first eligible provider in precedence, falling back on failure.
     *
     * @param  list<string>  $precedence  provider keys, most preferred first
     */
    public function fetchCandles(
        Instrument $instrument,
        Granularity $granularity,
        TimeWindow $window,
        array $precedence,
        string $capability = 'bars',
    ): RoutingResult {
        $attempts = [];
        $requested = null;

        foreach ($precedence as $provider) {
            $provider = (string) $provider;

            $adapter = $this->adapters->for($provider);
            if ($adapter === null) {
                $attempts[] = new RoutingAttempt($provider, RoutingOutcome::NoAdapter);

                continue;
            }

            if (! $this->declaresCapability($provider, $capability, $instrument)) {
                $attempts[] = new RoutingAttempt($provider, RoutingOutcome::Unsupported,
                    "provider_capabilities says it cannot serve {$capability}");

                continue;
            }

            // The adapter answers this, because only it knows what identifier its source needs.
            if (! $adapter->supports($instrument, $granularity)) {
                $attempts[] = new RoutingAttempt($provider, RoutingOutcome::NoMapping,
                    'no provider_instrument_map entry, or granularity unsupported');

                continue;
            }

            if ($adapter instanceof ReportsAvailability && ! $adapter->isAvailable()) {
                $attempts[] = new RoutingAttempt($provider, RoutingOutcome::Unavailable,
                    'adapter reports it is not usable right now');

                continue;
            }

            // A FALLBACK never spends the last 20 % of a provider's own budget (doc 17 Z2, 23 Nov): bars can be fetched
            // again later, a blocked account cannot be unblocked today. The intended provider is never held back here.
            if ($requested !== null && ($why = $this->usage->overBudget($provider, $this->limits->for($provider))) !== null) {
                $attempts[] = new RoutingAttempt($provider, RoutingOutcome::RateLimited, $why);

                continue;
            }

            // First provider that could actually be asked is the one precedence INTENDED. Anything
            // that serves after it is a fallback, and is reported as one.
            $requested ??= $provider;

            try {
                $bars = $adapter->fetch($instrument, $granularity, $window);
                $attempts[] = new RoutingAttempt($provider, RoutingOutcome::Used, count($bars).' bars');

                $result = new RoutingResult($bars, $provider, $requested, $attempts);
                $this->record($instrument, $capability, $result);

                return $result;
            } catch (Throwable $e) {
                $attempts[] = new RoutingAttempt(
                    $provider,
                    $this->isRateLimited($provider, $e) ? RoutingOutcome::RateLimited : RoutingOutcome::Failed,
                    substr($e->getMessage(), 0, 160),
                );
            }
        }

        // Every provider exhausted. Return nothing and say so — an empty result is a fact about
        // our reach, and inventing or interpolating bars here would be fabricating market data.
        $result = new RoutingResult([], null, $requested, $attempts);
        $this->record($instrument, $capability, $result);

        return $result;
    }

    /**
     * The first source that could serve this request, without asking it anything.
     *
     * For work that must stay on ONE source across many calls — a backfill walking a series
     * backwards, where switching provider mid-walk would interleave two vendors' idea of the same
     * history. Eligibility is decided here so there is one definition of it, not two.
     *
     * @param  list<string>  $precedence
     */
    public function firstEligible(
        Instrument $instrument,
        Granularity $granularity,
        array $precedence,
        string $capability = 'bars',
    ): ?CandleAcquisition {
        foreach ($precedence as $provider) {
            $adapter = $this->adapters->for((string) $provider);

            if ($adapter === null
                || ! $this->declaresCapability((string) $provider, $capability, $instrument)
                || ! $adapter->supports($instrument, $granularity)
                || ($adapter instanceof ReportsAvailability && ! $adapter->isAvailable())) {
                continue;
            }

            return $adapter;
        }

        return null;
    }

    /**
     * Does the provider declare this capability for this instrument's venue?
     *
     * Absence of a row is UNKNOWN, not denial — several fact types have no rows at all, and
     * treating unknown as "cannot" would make every one of them unroutable. Only an explicit
     * `is_supported = 0` blocks.
     */
    private function declaresCapability(string $provider, string $capability, Instrument $instrument): bool
    {
        $venue = $instrument->segment?->exchange?->code;

        $blocked = DB::table('provider_capabilities')
            ->where('provider', $provider)
            ->where('fact_type', $capability)
            ->when($venue !== null, fn ($q) => $q->whereIn('venue_code', ['*', $venue]), fn ($q) => $q->where('venue_code', '*'))
            ->where('is_supported', false)
            ->exists();

        return ! $blocked;
    }

    /**
     * Rate-limit detection uses the provider's OWN declared signals (Step 2), so a new source
     * describes its refusals in config rather than needing a branch here.
     */
    private function isRateLimited(string $provider, Throwable $e): bool
    {
        $signals = $this->limits->for($provider)->retryOnSignals;
        if ($signals === []) {
            return false;
        }

        $message = strtolower($e->getMessage());
        foreach ($signals as $signal) {
            if (str_contains($message, strtolower((string) $signal))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A fallback must be visible; a clean primary hit should not be noise.
     *
     * The same record is also persisted, because a log line cannot be counted and the Provider
     * Master needs "how many refusals this provider had today", not "there was one at 09:14".
     * No routing decision depends on this — it is recorded after the choice is already made.
     */
    private function record(Instrument $instrument, string $capability, RoutingResult $result): void
    {
        $this->health->record($result, $capability, $instrument->id);

        $context = ['instrument_id' => $instrument->id, 'canonical_key' => $instrument->canonical_key,
            'capability' => $capability] + $result->toLogContext();

        if (! $result->succeeded()) {
            Log::warning('No provider could serve the request', $context);

            return;
        }

        if ($result->fellBack()) {
            Log::warning('Provider fallback', $context);
        }
    }
}
