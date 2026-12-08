<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Contracts\CandleAcquisition;
use App\Domain\MarketData\Acquisition\Enums\BarGrade;
use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\ControlCenter\CollectionCadence;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Provider\Limits\LimitDimension;
use App\Domain\MarketData\Provider\Limits\ProviderLimitRegistry;
use App\Domain\MarketData\Provider\Routing\ProviderRouter;
use App\Domain\MarketData\Services\MarketSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Slice 01, step 3 — fills `instrument_bars` for the instruments a COLLECTION POLICY selects.
 *
 * The shape of this service is the point of the slice. It is driven entirely by data:
 *   collection_policies → products/instruments → instrument_capabilities → provider_instrument_map
 * There is no hardcoded instrument list anywhere in it. Contrast SyncLiveCandlesCommand, which
 * carries a literal map (`'INDIAVIX' => ['NSE','99926017','nse_idx','']`) and needs a code edit to
 * add an instrument. Here, adding an instrument is a row.
 *
 * Three invariants it upholds:
 *  - `ts_utc` is written as true UTC. SmartAPI returns ISO timestamps carrying +05:30; Carbon
 *    retains that offset and `->utc()` converts it. Writing the local wall clock instead is exactly
 *    the defect that made candles and option-chain captures unjoinable by 5h30m.
 *  - Capability is CHECKED, not assumed: an instrument that does not declare `bars` is skipped, so
 *    a future asset class without a bar stream needs no special case here.
 *  - Provider precedence with fallback: a provider that cannot answer is skipped; all failing means
 *    no rows, never wrong rows.
 *
 * The sync watermark is derived from `MAX(ts_utc)` in `instrument_bars` itself rather than a
 * separate checkpoint table — the store is self-describing, and one less thing can disagree with it.
 */
final class InstrumentBarSync
{
    /** Cold-start lookback when an instrument has no bars yet, bounded by the policy's history depth. */
    private const COLD_START_DAYS = 5;

    /** Re-fetch this far behind the watermark so a bar that was still forming is corrected. */
    private const OVERLAP_MINUTES = 3;

    /**
     * Used only when the selected source declares no window cap of its own.
     *
     * The real figure is provider policy and lives in config/provider_limits.php — a source that
     * caps its range tighter must not be walked in chunks this engine picked. This constant is the
     * engine's conservative behaviour when nothing is declared, not an authority on any provider.
     */
    private const FALLBACK_BACKFILL_CHUNK_DAYS = 30;

    /** Forward windows one sync run may walk to catch up after a long stop (6 × 30 days); the next run continues. */
    private const CATCH_UP_WINDOWS = 6;

    /** Days without one stored bar, inside a series, that count as a hole for the backfill (NSE never closes > 5). */
    private const HOLE_DAYS = 7;

    public function __construct(
        // The engine names NO provider. It asks the registry for the adapter the policy's
        // precedence selects, and every source — broker, data vendor, exchange feed, file drop —
        // reaches canonical storage through the same port and the same writer.
        private readonly CandleAcquisitionRegistry $adapters,
        private readonly BarWriter $writer,
        // Authorization has ONE source. This service previously carried its own
        // collection_policies query — a third copy of the same rule alongside the quote poll and
        // the chain catalog, any of which could drift into a different answer to "should we
        // collect this?". Where/how (provider map) and when (schedule) stay elsewhere.
        private readonly ActiveCollectionCatalog $collection,
        // Declared provider capacity. The engine reads a source's window cap rather than assuming
        // one, and still names no provider — it asks whichever adapter precedence selected.
        private readonly ProviderLimitRegistry $limits,
        // Chooses which source serves a request and falls back when one refuses, recording both.
        private readonly ProviderRouter $router,
        // How OFTEN a policy wants collecting, which the scheduler's fixed tick cannot express.
        private readonly CollectionCadence $cadence,
        // When each venue trades (holidays included): nothing is asked of a closed market.
        private readonly MarketSession $session,
    ) {}

    /**
     * A venue's market is trading at $at, or closed less than 10 minutes ago (its last bars still land). 24 Nov 2026:
     * ~2,800 SmartAPI requests an hour went out for MCX while it was closed (a holiday morning), with refusals all day.
     * An instrument whose venue has no known hours (no session key) is always asked.
     */
    private function venueTrading(Instrument $instrument, CarbonImmutable $at): bool
    {
        $code = $this->segmentCodes[$instrument->exchange_segment_id] ??= (string) DB::table('exchange_segments')
            ->where('id', $instrument->exchange_segment_id)->value('code');
        $key = $code === '' ? null : $this->session->sessionKeyForSegment($code);
        if ($key === null || $this->session->isOpen($key, $at)) {
            return true;
        }
        $close = $this->session->closeAt($key, $at);
        $wasOpen = $close !== null && $this->session->isOpen($key, $close);

        return $wasOpen && $at->greaterThanOrEqualTo($close) && $at->lessThanOrEqualTo($close->addMinutes(10));
    }

    /** @var array<int, string> exchange_segment_id => code, per run */
    private array $segmentCodes = [];

    /** @return list<string> provider keys, most preferred first */
    /** Wait out the option-chain capture's busy seconds (:00 to the configured second) before asking a source. */
    private function yieldToCapture(): void
    {
        $until = (int) config('marketdata.futures_acquisition.yield_to_capture_seconds', 0);
        if ($until <= 0 || ! config('marketdata.capture.enabled')) {
            return;
        }
        $second = (int) gmdate('s');
        if ($second < $until) {
            sleep($until - $second);
        }
    }

    private function precedenceFor(object $policy): array
    {
        $precedence = json_decode((string) ($policy->provider_precedence ?? ''), true);

        return is_array($precedence) && $precedence !== [] ? array_values($precedence) : ['smartapi'];
    }

    /**
     * @return array{instruments: int, bars: int, skipped: int, failed: int}
     */
    public function sync(?CarbonImmutable $asOf = null, bool $dryRun = false, bool $force = false): array
    {
        $asOf ??= CarbonImmutable::now('UTC');
        $result = ['instruments' => 0, 'bars' => 0, 'skipped' => 0, 'not_due' => 0, 'failed' => 0];

        foreach ($this->policies() as $policy) {
            // The scheduler wakes on a fixed tick; the policy says how often it wants collecting.
            // Without this the two were the same thing, and cadence_seconds described nothing.
            // Reported separately from `skipped` because "not yet due" is the system working, while
            // "no bars capability" is an instrument that will never be collected by this run.
            if (! $force && ! $this->cadence->isDue($policy, $asOf)) {
                $result['not_due']++;

                continue;
            }

            // Stamped up front, so a sweep that crashes halfway cannot re-enter on the very next
            // tick and retry a failing provider as fast as the scheduler can call it.
            if (! $dryRun) {
                $this->cadence->stamp($policy, $asOf);
            }

            // Strict, deliberately. An earlier `?? Timeframe::M1` fallback silently rewrote every
            // unrecognised granularity to 1-minute — so a policy asking for hourly bars would have
            // quietly collected minute bars and looked successful. A policy we cannot honour is a
            // configuration error and must be visible, not absorbed.
            $timeframe = Timeframe::tryFrom((string) $policy->granularity);
            if ($timeframe === null) {
                $result['failed']++;
                Log::warning('Collection policy names an unknown granularity — skipped', [
                    'policy_id' => $policy->id, 'granularity' => $policy->granularity,
                ]);

                continue;
            }

            foreach ($this->instrumentsFor($policy, $asOf) as $instrument) {
                if (! $this->declares($instrument->id, 'bars')) {
                    $result['skipped']++;

                    continue;
                }
                if (! $this->venueTrading($instrument, $asOf)) {
                    $result['closed'] = ($result['closed'] ?? 0) + 1;   // its market is closed: nothing new to ask for

                    continue;
                }

                $result['instruments']++;
                $this->yieldToCapture();

                try {
                    $result['bars'] += $this->syncOne($instrument, $policy, $timeframe, $asOf, $dryRun);
                } catch (\Throwable $e) {
                    // One instrument failing must never abort the run — the remaining contracts are
                    // still collectable, and for a prospective-only fact a lost minute is permanent.
                    $result['failed']++;
                    Log::warning('Bar sync failed for instrument', [
                        'instrument_id' => $instrument->id,
                        'canonical_key' => $instrument->canonical_key,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $result;
    }

    /**
     * Walk history BACKWARDS for every policy that asked for it, until `history_depth_days` is
     * satisfied. Separate entry point from sync() because the two answer different questions —
     * sync keeps the series current, backfill gives it a past — but they deliberately share this
     * class's identity, provider and writer path so a backfilled bar is indistinguishable from a
     * live one once stored.
     *
     * Bounded and resumable: each run walks at most `maxChunks` windows per instrument and stops.
     * Re-running continues from the oldest stored bar, so a five-year history is filled over many
     * short runs instead of one request that a rate limit would kill halfway through.
     *
     * Dated futures are skipped — a contract that has not traded cannot be backfilled, which is
     * what the wizard means by "forward only".
     *
     * NOT gated by `cadence_seconds`, deliberately. Cadence answers "how often should this series be
     * brought up to date", which is a question about live collection; history is already bounded by
     * `backfill_enabled`, `history_depth_days` and `maxChunks`, and it resumes from the oldest bar
     * rather than the newest. Applying the live gate here would let a five-minute cadence throttle a
     * deliberate operator-run backfill to one chunk per five minutes.
     *
     * @return array{instruments: int, bars: int, complete: int, failed: int}
     */
    public function backfill(int $maxChunks = 4, bool $dryRun = false, ?string $onlySymbol = null): array
    {
        $result = ['instruments' => 0, 'bars' => 0, 'complete' => 0, 'failed' => 0];
        $asOf = CarbonImmutable::now('UTC');

        foreach ($this->policies() as $policy) {
            if (! (bool) ($policy->backfill_enabled ?? false)) {
                continue;
            }

            $timeframe = Timeframe::tryFrom((string) $policy->granularity);
            $depthDays = (int) ($policy->history_depth_days ?? 0);
            if ($timeframe === null || $depthDays <= 0) {
                continue;
            }

            $target = $asOf->subDays($depthDays)->startOfDay();

            foreach ($this->instrumentsFor($policy) as $instrument) {
                if (in_array($instrument->kind, [Instrument::KIND_FUTURE, Instrument::KIND_OPTION], true)) {
                    continue;
                }
                if ($onlySymbol !== null && strcasecmp((string) $instrument->symbol, $onlySymbol) !== 0) {
                    continue;
                }
                if (! $this->declares($instrument->id, 'bars')) {
                    continue;
                }

                $adapter = $this->adapterFor($instrument, $policy, $timeframe);
                if ($adapter === null) {
                    continue;
                }

                $result['instruments']++;

                try {
                    [$bars, $done] = $this->backfillOne($instrument, $adapter, $timeframe, $target, $asOf, $maxChunks, $dryRun);
                    $result['bars'] += $bars;
                    $result['complete'] += $done ? 1 : 0;
                } catch (\Throwable $e) {
                    $result['failed']++;
                    Log::warning('Bar backfill failed for instrument', [
                        'instrument_id' => $instrument->id,
                        'canonical_key' => $instrument->canonical_key,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $result;
    }

    /** @return array{0: int, 1: bool} bars written, and whether the target depth is now reached */
    private function backfillOne(
        Instrument $instrument, CandleAcquisition $adapter, Timeframe $timeframe,
        CarbonImmutable $target, CarbonImmutable $asOf, int $maxChunks, bool $dryRun,
    ): array {
        $granularity = $this->granularityFor($timeframe);

        // The window this source will actually honour is DECLARED policy, not an engine choice —
        // a provider that caps its range tighter must not be walked in chunks we picked.
        $chunkDays = (int) $this->limits->for($adapter->provider())
            ->limit(LimitDimension::MaxWindowDays, 'bars')
            ->valueOr(self::FALLBACK_BACKFILL_CHUNK_DAYS);

        // A hole inside the stored series is filled first, newest hole first, then the walk goes on from the oldest bar
        // (8 Dec 2026: India VIX held nothing 6 Aug–5 Nov while the walk only ever went back from its oldest bar).
        $hole = $this->newestHole($instrument->id, $granularity, $target);
        if ($hole !== null) {
            [$holeFrom, $holeTo] = $hole;
            $written = $this->walkBack($instrument, $adapter, $granularity, $holeTo, $holeFrom, $chunkDays, $maxChunks, $dryRun, $cursorAfter);
            if ($written > 0 || $cursorAfter->greaterThan($holeFrom)) {
                return [$written, false];   // still busy in the hole (or it gave bars): the next run looks again
            }
            Log::info('Bar backfill: the source has nothing for this hole, walking on from the oldest bar', [
                'instrument_id' => $instrument->id, 'from' => $holeFrom->toDateString(), 'to' => $holeTo->toDateString(),
            ]);
        }

        // Start from the oldest bar we hold; with none, from now — the first window then doubles as
        // a cold start and the walk proceeds backwards from there.
        $cursor = $this->earliestBar($instrument->id, $timeframe) ?? $asOf;
        $written = $this->walkBack($instrument, $adapter, $granularity, $cursor, $target, $chunkDays, $maxChunks, $dryRun, $cursor);

        return [$written, $cursor->lessThanOrEqualTo($target)];
    }

    /**
     * The newest stretch of more than HOLE_DAYS calendar days without one stored bar, between the target and the newest
     * bar: [end of the last stored day before it, start of the first stored day after it] (UTC).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    private function newestHole(int $instrumentId, Granularity $granularity, CarbonImmutable $target): ?array
    {
        $days = DB::table('instrument_bars')
            ->where('instrument_id', $instrumentId)->where('granularity', $granularity->value)
            ->where('ts_utc', '>=', $target->toDateTimeString())
            ->selectRaw('DATE(ts_utc) as d, MIN(ts_utc) as first_ts, MAX(ts_utc) as last_ts')
            ->groupByRaw('DATE(ts_utc)')->orderByDesc('d')->get();
        for ($i = 0; $i + 1 < $days->count(); $i++) {
            [$after, $before] = [$days[$i], $days[$i + 1]];
            $gap = CarbonImmutable::parse((string) $before->d, 'UTC')->diffInDays(CarbonImmutable::parse((string) $after->d, 'UTC'));
            if ($gap > self::HOLE_DAYS) {
                return [CarbonImmutable::parse((string) $before->last_ts, 'UTC'), CarbonImmutable::parse((string) $after->first_ts, 'UTC')];
            }
        }

        return null;
    }

    /** Backwards from $cursor to $floor in source-sized windows; $cursorOut = where it stopped. Returns bars written. */
    private function walkBack(
        Instrument $instrument, CandleAcquisition $adapter, Granularity $granularity,
        CarbonImmutable $cursor, CarbonImmutable $floor, int $chunkDays, int $maxChunks, bool $dryRun, ?CarbonImmutable &$cursorOut,
    ): int {
        $written = 0;
        $target = $floor;

        for ($chunk = 0; $chunk < $maxChunks; $chunk++) {
            if ($cursor->lessThanOrEqualTo($target)) {
                break;
            }

            $windowTo = $cursor;
            $windowFrom = $windowTo->subDays($chunkDays);
            if ($windowFrom->lessThan($target)) {
                $windowFrom = $target;
            }

            $bars = $adapter->fetch($instrument, $granularity, new TimeWindow($windowFrom, $windowTo, $granularity));

            if ($bars === []) {
                // A silent window is normal deep in history (holidays, pre-listing). Keep walking
                // rather than concluding the series has ended, but stop advancing the cursor past
                // the target so the loop still terminates.
                $cursor = $windowFrom;

                continue;
            }

            if (! $dryRun) {
                $write = $this->writer->write(
                    $instrument,
                    $granularity,
                    $adapter->provider(),
                    BarGrade::ObservedPrimary,
                    $bars,
                );

                if ($write->hasConflicts()) {
                    Log::warning('Canonical bar conflict refused during backfill', [
                        'instrument_id' => $instrument->id,
                        'provider' => $adapter->provider(),
                        'conflicts' => count($write->conflicts),
                        'first' => $write->conflicts[0]->describe(),
                    ]);
                }
            }

            $written += count($bars);
            $cursor = $windowFrom;
        }
        $cursorOut = $cursor;

        return $written;
    }

    private function syncOne(
        Instrument $instrument, object $policy, Timeframe $timeframe,
        CarbonImmutable $asOf, bool $dryRun
    ): int {
        $from = $this->watermark($instrument->id, $timeframe)
            ?->subMinutes(self::OVERLAP_MINUTES)
            ?? $asOf->subDays(min(self::COLD_START_DAYS, $policy->history_depth_days ?? self::COLD_START_DAYS));

        if ($from->gte($asOf)) {
            return 0;   // already current
        }

        $granularity = $this->granularityFor($timeframe);
        $precedence = $this->precedenceFor($policy);

        // Forward from the watermark ONE source window at a time. Asked as one long window, SmartAPI answered only its
        // last ~30 days and the watermark jumped over the rest: India VIX lost 6 Aug–5 Nov 2026 and the BANKNIFTY /
        // FINNIFTY / MIDCPNIFTY indexes 6 Aug–22 Oct when they were switched on again (8 Dec 2026). A window that
        // cannot be read stops the walk, so the next run asks for it again instead of jumping past it.
        $span = $this->windowDays($precedence);
        $fetched = 0;
        for ($i = 0; $i < self::CATCH_UP_WINDOWS && $from->lt($asOf); $i++) {
            $to = $from->addDays($span)->min($asOf);
            [$n, $ok] = $this->syncWindow($instrument, $granularity, $precedence, $from, $to, $dryRun);
            $fetched += $n;
            if (! $ok) {
                break;
            }
            $from = $to;
        }

        return $fetched;
    }

    /**
     * The longest window every source in the precedence honours (each provider's declared max_window_days, else the
     * engine's conservative fallback) — the router may fall back to any of them mid-walk.
     *
     * @param  list<string>  $precedence
     */
    private function windowDays(array $precedence): int
    {
        $days = [];
        foreach ($precedence as $provider) {
            $days[] = (int) $this->limits->for((string) $provider)
                ->limit(LimitDimension::MaxWindowDays, 'bars')
                ->valueOr(self::FALLBACK_BACKFILL_CHUNK_DAYS);
        }

        return max(1, $days === [] ? self::FALLBACK_BACKFILL_CHUNK_DAYS : min($days));
    }

    /**
     * @param  list<string>  $precedence
     * @return array{0: int, 1: bool} bars fetched, and whether the window was read (false = stop the walk here)
     */
    private function syncWindow(
        Instrument $instrument, Granularity $granularity, array $precedence,
        CarbonImmutable $from, CarbonImmutable $to, bool $dryRun,
    ): array {
        // The router picks a source from precedence, falls back if one refuses, and records why.
        // Normalized, UTC, source-agnostic: whatever identifier, window format or timezone the
        // source needed was the adapter's problem and stopped at its boundary.
        $routed = $this->router->fetchCandles(
            $instrument, $granularity, new TimeWindow($from, $to, $granularity), $precedence, 'bars',
        );

        $bars = $this->withOpenInterest($instrument, $routed->bars, $granularity);

        if (! $routed->succeeded()) {
            return [count($bars), false];
        }
        if ($bars === [] || $dryRun) {
            return [count($bars), true];
        }

        // Live capture and historical backfill go through the SAME canonical writer, whichever
        // source produced the bars. This service used to carry its own upsert, which made it a
        // second definition of "what a duplicate is" and — worse — a last-write-wins path: the
        // overlap window re-fetches trailing bars, so a provider restatement would silently
        // overwrite a stored bar with no record that the two ever disagreed. BarWriter collapses
        // identical bars, restates only inside the finalization window, and REFUSES conflicts.
        // That guarantee is what makes a second source safe to add.
        $result = $this->writer->write(
            $instrument,
            $granularity,
            (string) $routed->usedProvider,
            BarGrade::ObservedPrimary,
            $bars,
        );

        if ($result->hasConflicts()) {
            Log::warning('Canonical bar conflict refused during live sync', [
                'instrument_id' => $instrument->id,
                'canonical_key' => $instrument->canonical_key,
                'provider' => $routed->usedProvider,
                'conflicts' => count($result->conflicts),
                'first' => $result->conflicts[0]->describe(),
            ]);
        }

        return [$result->counts->fetched, true];
    }

    /**
     * The source that should serve this instrument, per the policy's precedence.
     *
     * STEP 1 SEMANTICS: this is still precedence — first eligible wins — deliberately, because
     * proving two sources independently through one port comes before choosing between them.
     * Capacity, health and cost belong to a router, not here.
     *
     * Eligibility is asked of the adapter (`supports`), never inferred: only the adapter knows
     * whether it holds an identifier for this instrument and can serve this granularity.
     */
    private function adapterFor(Instrument $instrument, object $policy, Timeframe $timeframe): ?CandleAcquisition
    {
        // Eligibility lives in ONE place. A backfill deliberately stays on a single source for the
        // whole walk — switching mid-series would interleave two vendors' idea of the same history
        // — so it asks for the first eligible provider rather than routing each window.
        return $this->router->firstEligible(
            $instrument,
            $this->granularityFor($timeframe),
            $this->precedenceFor($policy),
            'bars',
        );
    }

    /**
     * Both enums now spell granularity identically, so this is a context hop, not a translation.
     * It stays as a named method rather than an inline `Granularity::from(...)` so there is exactly
     * one place to look if the two vocabularies ever drift again — and it will throw loudly here
     * rather than write an unrecognised token into the fact store.
     */
    private function granularityFor(Timeframe $timeframe): Granularity
    {
        return Granularity::from($timeframe->value);
    }

    /**
     * Provider volume is untrusted input. SmartAPI returns NEGATIVE volumes on some bars (verified
     * 2026-07-28: NATURALGAS 26-Aug reported -38 and -76), which a real market cannot produce.
     *
     * Such a value is rejected to NULL rather than coerced to 0: null says "we do not know this
     * bar's volume", 0 says "no contracts traded in this minute". Those are different claims, and
     * only one of them is true. Rejecting also stops one bad value failing an entire 500-row batch
     * and discarding good bars alongside it — which is what it did before this guard.
     */
    private function volume(?string $raw, int &$rejected): ?int
    {
        if ($raw === null || ! is_numeric($raw)) {
            return null;
        }

        $value = (float) $raw;
        if ($value < 0 || $value > PHP_INT_MAX) {
            $rejected++;

            return null;
        }

        return (int) $value;
    }

    /** @return Collection<int, object> */
    /**
     * Attach open interest to each bar from the quote observed in that same minute.
     *
     * No candle endpoint we have returns OI — SmartAPI's and Fyers' history responses both carry
     * OHLCV only, which is why `instrument_bars.open_interest` was written NULL on every one of
     * 139k rows while the number itself was sitting in `instrument_quotes` all along.
     *
     * It must be attached HERE, before the first write, not added afterwards. BarWriter treats a
     * stored NULL against an incoming value as a CONFLICT and refuses it — correctly, since it
     * cannot tell a late enrichment from a provider disagreeing with itself. So a bar written
     * without OI can only gain it inside the finalization window, and never after.
     *
     * The semantic is deliberately narrow and worth stating: this is the last OI OBSERVED during
     * that minute by the quote poll, not an exchange-published per-bar OI. A minute with no quote
     * keeps NULL rather than borrowing a neighbour's value — carrying OI forward across a gap would
     * invent an observation that was never made, and OI research is precisely where that lie would
     * be believed.
     *
     * @param  Bar[]  $bars
     * @return Bar[]
     */
    private function withOpenInterest(Instrument $instrument, array $bars, Granularity $granularity): array
    {
        if ($bars === [] || $granularity !== Granularity::M1) {
            // Only the 1-minute series aligns 1:1 with the quote cadence. A coarser bar would need
            // a defined rule for which observation within it counts, and inventing one here would
            // be guessing rather than recording.
            return $bars;
        }

        $stamps = array_map(fn (Bar $b) => $b->ts->format('Y-m-d H:i:s'), $bars);

        $oiByMinute = DB::table('instrument_quotes')
            ->where('instrument_id', $instrument->id)
            ->whereIn('ts_utc', $stamps)
            ->whereNotNull('open_interest')
            ->orderBy('ts_utc')
            ->pluck('open_interest', 'ts_utc');

        if ($oiByMinute->isEmpty()) {
            return $bars;
        }

        return array_map(function (Bar $bar) use ($oiByMinute) {
            $oi = $oiByMinute[$bar->ts->format('Y-m-d H:i:s')] ?? null;

            // Bars already carrying OI from a source that supplies it are left untouched.
            if ($oi === null || $bar->oi !== null) {
                return $bar;
            }

            return new Bar($bar->ts, $bar->open, $bar->high, $bar->low, $bar->close, $bar->volume, (float) $oi);
        }, $bars);
    }

    private function policies(): Collection
    {
        return $this->collection->activePolicies(ActiveCollectionCatalog::FACT_BARS);
    }

    /** @return Collection<int, Instrument> */
    /**
     * The instruments a policy collects. The LIVE sync skips contracts that expired before yesterday (IST): nothing new
     * can arrive for them, yet a product scope kept asking for every contract ever onboarded — 24 Nov 2026: expired
     * Aug/Sep/Oct gold, silver and natural gas were requested every 2 minutes beside SmartAPI's refusals. Yesterday's
     * expiry stays one more day so its last bars still land. The history backfill keeps every contract.
     *
     * A continuous series is never fetched (kind continuous_future: derived from the dated contracts, no broker token by
     * design, migration 2026_07_29_110000; market:verify-canonical requires 0 bars on it). A product scope picked up the
     * crude and natural gas ones every 2 minutes ("No provider could serve", ~540 lines a day until 27 Nov 2026).
     */
    private function instrumentsFor(object $policy, ?CarbonImmutable $liveAt = null): Collection
    {
        $live = $liveAt !== null;
        $since = $live ? $liveAt->setTimezone('Asia/Kolkata')->subDay()->toDateString() : null;

        return Instrument::query()
            ->where('is_active', true)
            ->where('kind', '!=', Instrument::KIND_CONTINUOUS_FUTURE)
            ->when(
                $policy->scope_type === 'product',
                fn ($q) => $q->where('product_id', $policy->scope_id),
                fn ($q) => $q->whereKey($policy->scope_id),
            )
            ->when($live, fn ($q) => $q->where(fn ($w) => $w->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', $since)))
            ->get();
    }

    private function declares(int $instrumentId, string $capability): bool
    {
        return DB::table('instrument_capabilities')
            ->where('instrument_id', $instrumentId)->where('capability', $capability)->exists();
    }

    /**
     * The highest-priority provider that has a mapping for this instrument. Precedence is policy
     * data, so switching primary provider is a config change, not a code change.
     */
    private function providerMapping(int $instrumentId, object $policy): ?object
    {
        $precedence = json_decode((string) $policy->provider_precedence, true) ?: ['smartapi'];

        foreach ($precedence as $provider) {
            $mapping = DB::table('provider_instrument_map')
                ->where('instrument_id', $instrumentId)
                ->where('provider', $provider)
                ->where('is_active', true)
                ->first();

            // Only SmartAPI serves historical bars today (Kotak has none; Fyers is not yet wired
            // for candles), so a mapping for another provider is not yet actionable.
            if ($mapping !== null && $provider === 'smartapi') {
                return $mapping;
            }
        }

        return null;
    }

    private function watermark(int $instrumentId, Timeframe $timeframe): ?CarbonImmutable
    {
        // Goes through granularityFor() rather than $timeframe->value directly. The two are now
        // identical, but this is the lookup that broke when they were not: it queried the policy's
        // spelling against rows stored in the fact vocabulary, matched nothing, and so the
        // watermark was always null — every run cold-started and re-fetched the whole 5-day window.
        $max = DB::table('instrument_bars')
            ->where('instrument_id', $instrumentId)
            ->where('granularity', $this->granularityFor($timeframe)->value)
            ->max('ts_utc');

        return $max !== null ? CarbonImmutable::parse($max, 'UTC') : null;
    }

    /** Oldest stored bar — where a backfill resumes from, walking further back each run. */
    private function earliestBar(int $instrumentId, Timeframe $timeframe): ?CarbonImmutable
    {
        $min = DB::table('instrument_bars')
            ->where('instrument_id', $instrumentId)
            ->where('granularity', $this->granularityFor($timeframe)->value)
            ->min('ts_utc');

        return $min !== null ? CarbonImmutable::parse($min, 'UTC') : null;
    }
}
