<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\ChainCaptureProvider;
use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\DTOs\CapturedChain;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\OptionStructure\Pipeline\CaptureProcessor;
use App\Domain\MarketData\Providers\AbstractChainCaptureProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Writes one option-chain snapshot per underlying (MD-2 forward capture). Provider-agnostic
 * since MSC-0 Layer A: it tries the configured chain-capture providers in priority order and
 * persists the first non-failed chain, stamping that provider's source — so a capture survives
 * one provider being down (per-underlying failover, one source per capture). Idempotent within
 * a capture instant via the unique key. The folding/quoting lives in each ChainCaptureProvider.
 */
final class OptionChainCaptureService
{
    public function __construct(
        private readonly ChainCaptureProviderRegistry $providers,
        private readonly MarketSession $session,
        private readonly DailyBaselineRecorder $baseline,
        private readonly SpotReferenceResolver $spot,
        private readonly ActiveCollectionCatalog $collection,
    ) {}

    /**
     * Capture every configured underlying whose market is open.
     *
     * $sessionFilter restricts the sweep to one session key (e.g. 'nse' or 'mcx'). The
     * scheduler runs NSE and MCX as two concurrent processes so neither serial cycle
     * exceeds the 1-min cadence budget (a single combined cycle overran 60s once the MCX
     * watch set grew, and withoutOverlapping then dropped every other minute — halving
     * intraday resolution, which is non-backfillable). Null = all sessions.
     *
     * @return array<int, array{underlying: string, status: string, legs: int, strikes: int, source: ?string}>
     */
    public function captureAll(bool $force = false, ?string $sessionFilter = null, ?string $providerPreference = null): array
    {
        // One cycle = one snapshot minute. Stamped ONCE here, at cycle start, and shared by every
        // underlying in the cycle — never re-read per chain. The chains are fetched serially, so a
        // per-chain now() made the minute bucket depend on WHERE in the cycle a chain landed: with
        // both markets live the cycle spans ~53s, so the last underlying (GOLD) landed at :52-:59
        // and slipped into the next minute whenever the cycle started a few seconds late. That
        // double-booked one minute and left its neighbour empty — GOLD scored ~85-91% while every
        // capture had actually succeeded (fail=0). The rows are one simultaneous snapshot of the
        // board, so they belong to the cycle's minute; truncating makes the bucket deterministic
        // and independent of both cycle span and start jitter.
        $cycleAt = CarbonImmutable::now()->startOfMinute();

        // Spot is memoized per (underlying, segment) for the cycle — shared across a symbol's
        // expiries and across providers. It must not survive INTO the next cycle, so the memo is
        // dropped at cycle start rather than relying on the process being short-lived.
        $this->spot->flush();

        $results = [];
        foreach ($this->collection->optionChainSpecs($sessionFilter) as $spec) {
            if (! $force && ! $this->session->isOpen($spec['session'])) {
                continue;
            }
            // One capture per targeted expiry. Default is [null] = the nearest expiry only, which is
            // byte-identical to the historic single-chain path; an underlying opts into more via its
            // 'expiry_count' (e.g. NIFTY/SENSEX = 4 near weeklies). Each expiry persists to its own
            // expiry_date row, so the capture_unique key keeps them distinct within the same minute.
            foreach ($this->expiriesToCapture($spec) as $expiry) {
                $specForExpiry = $expiry !== null ? ['expiry' => $expiry] + $spec : $spec;
                $results[] = $this->captureUnderlying($specForExpiry, $cycleAt, $providerPreference);
            }
        }

        return $results;
    }

    /**
     * The expiries to capture for one underlying this cycle: [null] (nearest — unchanged path) unless
     * its 'expiry_count' asks for more, in which case the next N distinct expiries from the primary
     * provider's instrument universe, nearest first.
     *
     * @param  array<string, mixed>  $spec
     * @return array<int, string|null>
     */
    private function expiriesToCapture(array $spec): array
    {
        $count = max(1, (int) ($spec['expiry_count'] ?? 1));
        if ($count === 1) {
            return [null];
        }

        $primary = $this->providers->ordered()[0] ?? null;
        $expiries = $primary instanceof AbstractChainCaptureProvider
            ? $primary->nextExpiries($spec, $count, $spec['expiry_mode'] ?? 'next')
            : [];

        return $expiries === [] ? [null] : $expiries;
    }

    /**
     * Providers in capture order, with $preference moved to the front when given (the other providers
     * stay as failover). Lets a scheduled run be pinned to a provider — kotak for full-tail chains,
     * smartapi for near-ATM ones — so the two work in parallel across concurrent runs instead of one
     * sitting idle as a pure fallback.
     *
     * @return array<int, ChainCaptureProvider>
     */
    private function orderedProviders(?string $preference): array
    {
        $providers = $this->providers->ordered();
        if ($preference === null) {
            return $providers;
        }

        $preferred = array_values(array_filter($providers, fn ($p) => $p->source() === $preference));
        $rest = array_values(array_filter($providers, fn ($p) => $p->source() !== $preference));

        return [...$preferred, ...$rest];
    }

    /**
     * @param  array{name: string, opt: string, fut: array{0: string, 1: string}, session: string}  $spec
     * @return array{underlying: string, status: string, legs: int, strikes: int, source: ?string}
     */
    public function captureUnderlying(array $spec, ?CarbonImmutable $cycleAt = null, ?string $providerPreference = null): array
    {
        $name = $spec['name'];
        // Standalone callers (a one-off manual capture) get their own single-chain cycle.
        $cycleAt ??= CarbonImmutable::now()->startOfMinute();

        foreach ($this->orderedProviders($providerPreference) as $provider) {
            try {
                $chain = $provider->captureChain($spec);
            } catch (\Throwable $e) {
                // A provider throwing (e.g. a Neo sidecar timeout / cURL 28) must NEVER abort the
                // capture — an exception means "this source can't fill it right now", so we fail
                // over to the next provider exactly as we would for a null/failed chain. Without
                // this, one Neo timeout threw past the loop and left a permanent minute-gap
                // instead of falling back to SmartAPI.
                report($e);

                continue;
            }
            if ($chain === null || $chain->failed()) {
                continue;   // this provider can't fill it — fail over to the next
            }

            $capture = $this->persist($chain, $provider->source(), $cycleAt);
            // Freeze today's immutable baseline from the first OK capture of the session.
            $this->baseline->ensure($capture->load('strikes'));

            return [
                'underlying' => $name, 'status' => $chain->status,
                'legs' => $chain->quotedLegs, 'strikes' => count($chain->rows),
                'source' => $provider->source(), 'expiry' => $chain->expiry,
            ];
        }

        return ['underlying' => $name, 'status' => 'failed', 'legs' => 0, 'strikes' => 0, 'source' => null, 'expiry' => $spec['expiry'] ?? null];
    }

    private function persist(CapturedChain $chain, string $source, CarbonImmutable $cycleAt): OptionChainCapture
    {
        $capture = DB::transaction(function () use ($chain, $source, $cycleAt) {
            // Match the capture_unique tuple by hand rather than via updateOrCreate. Truncating
            // captured_at to the minute makes a same-minute repeat collide with that unique index
            // where second-precision never did (a forced manual run alongside the scheduler, or a
            // cron double-fire), so the write has to be idempotent. updateOrCreate can't do it here:
            // its WHERE binds expiry_date raw, which matches MySQL's DATE column but not SQLite's
            // 'Y-m-d H:i:s' storage under the 'date' cast — green in CI, insert-then-throw in prod.
            // whereDate() normalises on both drivers. The capture is one board at one minute, so the
            // newest read simply wins.
            $attributes = [
                'exchange' => $chain->segment, 'future_ref' => $chain->futureRef,
                'spot_ref' => $chain->spotRef, 'spot_source' => $chain->spotSource,
                'future_lower_circuit' => $chain->futureLowerCircuit, 'future_upper_circuit' => $chain->futureUpperCircuit,
                'future_depth' => $chain->futureDepth,
                'future_oi' => $chain->futureOi,
                'atm_strike' => $chain->atm, 'leg_count' => $chain->quotedLegs, 'status' => $chain->status,
            ];

            $capture = OptionChainCapture::query()
                ->where('underlying', $chain->underlying)
                ->whereDate('expiry_date', $chain->expiry)
                ->where('captured_at', $cycleAt)
                ->where('source', $source)
                ->first();

            $capture
                ? $capture->fill($attributes)->save()
                : $capture = OptionChainCapture::create([
                    'underlying' => $chain->underlying, 'expiry_date' => $chain->expiry,
                    'captured_at' => $cycleAt, 'source' => $source,
                ] + $attributes);

            // Replace rather than append — otherwise a same-minute re-capture doubles the strikes.
            $capture->strikes()->delete();
            $capture->strikes()->createMany($chain->rows);

            return $capture;
        });

        $this->deriveStructure($capture);

        return $capture;
    }

    /**
     * Live-ingestion hook (docs/option-structure-engine/12): derive the option.* fact graph through the
     * SAME canonical pipeline the backfill uses. Runs after the capture is durably committed, is
     * config-gated (off by default), and is fully error-isolated — fact derivation must never break
     * capture ingestion.
     */
    private function deriveStructure(OptionChainCapture $capture): void
    {
        if (! config('option-structure.derive_on_capture', false)) {
            return;
        }

        try {
            $processor = app(CaptureProcessor::class);
            $processor->process($capture, $processor->resolveIndex($capture));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
