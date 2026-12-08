<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\ChainCaptureProvider;
use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\DTOs\CapturedChain;
use App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar;
use App\Domain\MarketData\Jobs\RegisterObservedOptionIdentitiesJob;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\OptionStructure\Pipeline\CaptureProcessor;
use App\Domain\MarketData\Providers\AbstractChainCaptureProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
        // Identity at first observation. Registration is idempotent and cannot fail a capture.
        private readonly OptionIdentityRegistrar $identities,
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
    public function captureAll(bool $force = false, ?string $sessionFilter = null, ?string $providerPreference = null, bool $only = false, bool $frontOnly = false, ?array $part = null): array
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

        $specs = $this->collection->optionChainSpecs($sessionFilter);
        if ($part !== null) {
            // --part=k/n: every n-th underlying from the k-th (7 Dec 2026: Angel answered slowly for hours and one MCX
            // run of four chains passed the minute; two runs of two chains side by side finish inside it)
            [$k, $n] = $part;
            $specs = array_values(array_filter($specs, fn ($i) => $i % $n === $k - 1, ARRAY_FILTER_USE_KEY));
        }

        $results = [];
        foreach ($specs as $spec) {
            if (! $force && ! $this->session->isOpen($spec['session'])) {
                continue;
            }
            // One capture per targeted expiry. Default is [null] = the nearest expiry only, which is
            // byte-identical to the historic single-chain path; an underlying opts into more via its
            // 'expiry_count' (e.g. NIFTY/SENSEX = 4 near weeklies). Each expiry persists to its own
            // expiry_date row, so the capture_unique key keeps them distinct within the same minute.
            if ($frontOnly) {
                // a spare (parallel) copy takes the front expiry only, full board (doc 18 R2)
                $spec = ['expiry_count' => 1, 'expiry_mode' => 'next', 'expiry_scopes' => []] + $spec;
            }
            foreach ($this->plannedExpiries($spec) as [$expiry, $scope]) {
                $specForExpiry = $expiry !== null ? ['expiry' => $expiry] + $spec : $spec;
                if ($scope !== null) {
                    $specForExpiry['strike_scope'] = $scope;
                }
                $results[] = $this->captureUnderlying($specForExpiry, $cycleAt, $providerPreference, $only);
            }
        }

        return $results;
    }

    /**
     * What to capture for one underlying this cycle: an ordered list of [expiry, strikeScope] pairs.
     *
     * `null` expiry keeps the historic "nearest expiry only" path byte-identical. `null` scope means
     * the full board, which is the default for every policy that has not opted into per-expiry
     * narrowing.
     *
     * Two addressing modes, matching how the onboard page stores them:
     *  - **fixed**: the operator pinned exact dates; expired ones simply drop out.
     *  - **rolling**: scopes are ordinal, so scope #1 always follows the front expiry.
     *
     * @param  array<string, mixed>  $spec
     * @return list<array{0: string|null, 1: array<string, mixed>|null}>
     */
    /**
     * The expiries one minute captures for an underlying: the policy's own plan (rolling nearest-N or pinned dates)
     * merged with its "Also store quarterly" ones (owner, 8 Dec 2026). One list, so an expiry asked for twice is
     * captured ONCE, at the wider strike setting (all strikes beats a band, a wider band beats a narrower), and each
     * entry says which rule(s) asked for it (scope `rules`: nearest · pinned · quarterly). The Feed Guard's expected
     * count reads this same list (market:feed-plan), so the guard and the capture never disagree.
     *
     * @param  array<string, mixed>  $spec
     * @return list<array{0: string|null, 1: array<string, mixed>|null}>
     */
    public function plannedExpiries(array $spec): array
    {
        $plan = $this->expiryPlan($spec);
        $q = (array) ($spec['quarterly'] ?? []);
        $mo = (array) ($spec['monthly'] ?? []);
        $held = HeldContracts::forUnderlying((string) ($spec['name'] ?? ''));
        if (empty($q['on']) && empty($mo['on']) && $held === []) {  // nothing to merge: the policy's own plan, tagged
            $rule = ($spec['expiry_mode'] ?? 'next') === 'fixed' ? 'pinned' : 'nearest';

            return array_map(fn (array $e) => [$e[0], ($e[1] ?? []) + ['rules' => $rule]], $plan);
        }
        $primary = $this->providers->ordered()[0] ?? null;
        if (! $primary instanceof AbstractChainCaptureProvider) {
            return $plan;
        }
        $listed = $primary->nextExpiries($spec, 400);   // every listed expiry from today (the broker's own list)
        $base = ($spec['expiry_mode'] ?? 'next') === 'fixed' ? 'pinned' : 'nearest';
        $merged = [];
        foreach ($plan as $i => [$expiry, $scope]) {
            // the historic "nearest only" entry has no date: it is the first listed expiry
            $expiry ??= $listed[$i] ?? null;
            if ($expiry === null) {
                return $plan;
            }
            $merged[$expiry] = ($scope ?? ['strike_mode' => 'full_chain']) + ['rules' => [$base]];
        }
        $today = CarbonImmutable::now('Asia/Kolkata');
        foreach ([['quarterly', $q, fn () => QuarterlyExpiries::pick($listed, $today)],
            ['monthly', $mo, fn () => QuarterlyExpiries::monthly($listed, $today)]] as [$rule, $cfg, $dates]) {
            if (empty($cfg['on'])) {
                continue;
            }
            $band = max(1, (int) ($cfg['atm_band'] ?? 20));
            foreach ($dates() as $date) {
                $mine = ['strike_mode' => 'atm_band', 'atm_band' => $band, 'rules' => [$rule]];
                $merged[$date] = isset($merged[$date]) ? self::wider($merged[$date], $mine) : $mine;
            }
        }
        // an open position's strikes on a stored expiry are always inside its band (owner, 8 Dec 2026): the band
        // widens to reach them while the position is open (applyStrikeScope), then is back to its own width
        foreach ($held as $date => $strikes) {
            if (isset($merged[$date])) {
                $merged[$date]['include_strikes'] = array_values(array_unique(array_merge($merged[$date]['include_strikes'] ?? [], $strikes)));
                $merged[$date]['rules'] = array_merge((array) $merged[$date]['rules'], ['held']);
            }
        }
        ksort($merged);
        $out = [];
        foreach ($merged as $date => $scope) {
            $scope['rules'] = implode(',', array_unique((array) $scope['rules']));
            $out[] = [$date, $scope];
        }

        return $out;
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $b @return array<string, mixed> */
    private static function wider(array $a, array $b): array
    {
        $full = fn (array $s) => ($s['strike_mode'] ?? 'full_chain') === 'full_chain' || empty($s['atm_band']);
        $keep = $full($a) ? $a : ($full($b) ? $b : ((int) $a['atm_band'] >= (int) $b['atm_band'] ? $a : $b));

        return ['rules' => array_merge((array) ($a['rules'] ?? []), (array) ($b['rules'] ?? []))] + $keep;
    }

    private function expiryPlan(array $spec): array
    {
        $scopes = array_values(array_filter((array) ($spec['expiry_scopes'] ?? []), 'is_array'));
        $count = max(1, (int) ($spec['expiry_count'] ?? 1));
        $mode = (string) ($spec['expiry_mode'] ?? 'next');

        if ($mode === 'fixed') {
            $today = CarbonImmutable::now()->toDateString();
            $plan = [];
            foreach ($scopes as $scope) {
                $date = (string) ($scope['date'] ?? '');
                if ($date !== '' && $date >= $today) {
                    $plan[] = [$date, $scope];
                }
            }
            usort($plan, fn (array $a, array $b) => $a[0] <=> $b[0]);

            // Every pinned expiry has passed: capture nothing rather than silently rolling
            // onto a contract the operator never asked for.
            return $plan;
        }

        if ($count === 1) {
            return [[null, $scopes[0] ?? null]];
        }

        $primary = $this->providers->ordered()[0] ?? null;
        $expiries = $primary instanceof AbstractChainCaptureProvider
            ? $primary->nextExpiries($spec, $count, $mode)
            : [];

        if ($expiries === []) {
            return [[null, $scopes[0] ?? null]];
        }

        return array_map(
            fn (string $expiry, int $i) => [$expiry, $scopes[$i] ?? null],
            $expiries,
            array_keys($expiries),
        );
    }

    /**
     * Providers in capture order, with $preference moved to the front when given (the other providers
     * stay as failover). Lets a scheduled run be pinned to a provider — kotak for full-tail chains,
     * smartapi for near-ATM ones — so the two work in parallel across concurrent runs instead of one
     * sitting idle as a pure fallback.
     *
     * @return array<int, ChainCaptureProvider>
     */
    private function orderedProviders(?string $preference, bool $only = false): array
    {
        $providers = $this->providers->ordered();
        if ($preference === null) {
            return $providers;
        }

        $preferred = array_values(array_filter($providers, fn ($p) => $p->source() === $preference));
        $rest = array_values(array_filter($providers, fn ($p) => $p->source() !== $preference));

        // --only: a spare copy from ONE broker; no failover, or the spare would duplicate the primary's broker
        return $only ? $preferred : [...$preferred, ...$rest];
    }

    /**
     * @param  array{name: string, opt: string, fut: array{0: string, 1: string}, session: string}  $spec
     * @return array{underlying: string, status: string, legs: int, strikes: int, source: ?string}
     */
    public function captureUnderlying(array $spec, ?CarbonImmutable $cycleAt = null, ?string $providerPreference = null, bool $only = false): array
    {
        $name = $spec['name'];
        // Standalone callers (a one-off manual capture) get their own single-chain cycle.
        $cycleAt ??= CarbonImmutable::now()->startOfMinute();

        foreach ($this->orderedProviders($providerPreference, $only) as $provider) {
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

            if ($only) {
                // a spare copy (doc 18): own tables, beside the main board, never touching it or its baseline
                $this->persistSpare($chain, $provider->source(), $cycleAt);

                return ['underlying' => $name, 'status' => $chain->status, 'legs' => $chain->quotedLegs,
                    'strikes' => count($chain->rows), 'source' => $provider->source().' (spare)', 'expiry' => $chain->expiry];
            }

            $capture = $this->persist($chain, $provider->source(), $cycleAt, $spec['strike_scope']['rules'] ?? null);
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

    private function persist(CapturedChain $chain, string $source, CarbonImmutable $cycleAt, ?string $rules = null): OptionChainCapture
    {
        $capture = DB::transaction(function () use ($chain, $source, $cycleAt, $rules) {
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
                'rules' => $rules,   // which collection rule(s) asked for this expiry (nearest · pinned · quarterly)
            ];

            // ONE live board per (underlying, expiry, minute), whichever broker read it (owner, 24 Nov 2026): two
            // runs on different brokers for the same minute (a deploy rebuilding the config cache mid-minute, 23 Nov
            // 14:49 IST) stored both. A board already saved by another broker stays unless this one has more legs.
            // The end-of-day bhavcopy is a different kind of record and is never matched here.
            $capture = OptionChainCapture::query()
                ->where('underlying', $chain->underlying)
                ->whereDate('expiry_date', $chain->expiry)
                ->where('captured_at', $cycleAt)
                ->where('source', '!=', 'bhavcopy')
                ->orderByRaw('source = ? desc', [$source])
                ->first();

            if ($capture !== null && $capture->source !== $source) {
                // Another broker already holds this minute's board: it stays, this one is kept as a spare beside it —
                // never one broker's board overwriting another's (owner 27 Nov 2026, doc 18).
                $this->persistSpare($chain, $source, $cycleAt);

                return $capture;
            }

            $existed = $capture !== null;
            $existed
                ? $capture->fill($attributes + ['source' => $source])->save()
                : $capture = OptionChainCapture::create([
                    'underlying' => $chain->underlying, 'expiry_date' => $chain->expiry,
                    'captured_at' => $cycleAt, 'source' => $source,
                ] + $attributes);

            // Replace rather than append — otherwise a same-minute re-capture doubles the strikes. Only a capture that
            // already existed has strikes to replace: deleting for a NEW one finds nothing but still takes range locks
            // on the strikes index, and two runs saving at once then deadlocked (T40, 23 Nov: a lost minute each time).
            if ($existed) {
                $capture->strikes()->delete();
            }
            $capture->strikes()->createMany($chain->rows);

            return $capture;
        }, 3);  // a deadlock that still happens is retried (Laravel re-runs the closure), never a lost minute

        $this->registerNewIdentities($chain);
        $this->deriveStructure($capture);

        return $capture;
    }

    /**
     * A second broker's board for a minute, in option_chain_spare_captures / _strikes (doc 18 R2). Idempotent per
     * (underlying, expiry, minute, source): a re-capture replaces that broker's own spare, nothing else.
     */
    private function persistSpare(CapturedChain $chain, string $source, CarbonImmutable $cycleAt): void
    {
        DB::transaction(function () use ($chain, $source, $cycleAt) {
            $key = ['underlying' => $chain->underlying, 'expiry_date' => $chain->expiry,
                'captured_at' => $cycleAt->format('Y-m-d H:i:s'), 'source' => $source];
            $old = DB::table('option_chain_spare_captures')->where('underlying', $chain->underlying)
                ->whereDate('expiry_date', $chain->expiry)->where('captured_at', $key['captured_at'])->where('source', $source)->value('id');
            if ($old !== null) {
                DB::table('option_chain_spare_strikes')->where('capture_id', $old)->delete();
                DB::table('option_chain_spare_captures')->where('id', $old)->delete();
            }
            $id = DB::table('option_chain_spare_captures')->insertGetId($key + [
                'exchange' => $chain->segment, 'future_ref' => $chain->futureRef, 'spot_ref' => $chain->spotRef,
                'future_oi' => $chain->futureOi, 'atm_strike' => $chain->atm, 'leg_count' => $chain->quotedLegs,
                'status' => $chain->status, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $cols = array_flip(['strike', 'ce_oi', 'ce_ltp', 'ce_volume', 'pe_oi', 'pe_ltp', 'pe_volume', 'ce_bid', 'ce_ask',
                'pe_bid', 'pe_ask', 'ce_bid_qty', 'ce_ask_qty', 'pe_bid_qty', 'pe_ask_qty']);
            $blank = array_fill_keys(array_keys($cols), null);   // every row the same columns, whatever this broker sends
            $rows = array_map(fn (array $r) => ['capture_id' => $id] + array_intersect_key($r, $cols) + $blank, $chain->rows);
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('option_chain_spare_strikes')->insert($chunk);
            }
        }, 3);
    }

    /**
     * Give every newly-seen contract a canonical identity, at the moment it is first observed.
     *
     * Identity used to arrive from a historical scan run after the fact, which meant a contract
     * captured today had no `instrument_id` until someone remembered to re-scan — and replay,
     * quotes and datasets had nothing to join on in the meantime. Registering here closes that gap:
     * from the first observation the contract is addressable.
     *
     * Outside the capture transaction, and unable to fail it. Option chain data is
     * non-backfillable; identity is fully recoverable by re-running the registrar. If those two
     * ever come into conflict the capture wins, so every error here is caught and logged.
     *
     * The capture only CHECKS (one indexed lookup, nothing once a board is known); the writing is
     * queued ({@see RegisterObservedOptionIdentitiesJob}). Registering a whole new board inline held
     * hundreds of row locks inside the capture run and cost the MCX open two minutes (T40, 30 Nov 2026).
     */
    private function registerNewIdentities(CapturedChain $chain): void
    {
        if ($chain->failed() || $chain->rows === [] || ! config('marketdata.options.register_identity_on_capture', true)) {
            return;
        }

        try {
            $contracts = array_map(fn (array $row) => (object) [
                'exchange' => $chain->segment,
                'underlying' => $chain->underlying,
                'expiry_date' => $chain->expiry,
                'strike' => $row['strike'] ?? null,
            ], $chain->rows);

            $new = $this->identities->unseen($contracts);

            if ($new !== []) {
                RegisterObservedOptionIdentitiesJob::dispatch(
                    $chain->segment, $chain->underlying, (string) $chain->expiry,
                    array_values(array_map(fn (object $c) => $c->strike, $new)),
                );
            }
        } catch (\Throwable $e) {
            // Never let identity cost us a capture — see the note above.
            Log::warning('Live option identity registration failed; capture kept', [
                'underlying' => $chain->underlying, 'expiry' => $chain->expiry,
                'error' => $e->getMessage(),
            ]);
        }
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
