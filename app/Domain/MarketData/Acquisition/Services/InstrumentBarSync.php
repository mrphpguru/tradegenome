<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Enums\BarGrade;
use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Providers\SmartApiMarketDataProvider;
use Carbon\CarbonImmutable;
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
     * Days per backfill request. SmartAPI caps the range it will return for intraday candles, and
     * a window that exceeds it fails rather than truncating — so this is a provider limit, not a
     * tuning knob.
     */
    private const BACKFILL_CHUNK_DAYS = 30;

    public function __construct(
        private readonly SmartApiMarketDataProvider $smartApi,
        private readonly BarWriter $writer,
        // Authorization has ONE source. This service previously carried its own
        // collection_policies query — a third copy of the same rule alongside the quote poll and
        // the chain catalog, any of which could drift into a different answer to "should we
        // collect this?". Where/how (provider map) and when (schedule) stay elsewhere.
        private readonly ActiveCollectionCatalog $collection,
    ) {}

    /**
     * @return array{instruments: int, bars: int, skipped: int, failed: int}
     */
    public function sync(?CarbonImmutable $asOf = null, bool $dryRun = false): array
    {
        $asOf ??= CarbonImmutable::now('UTC');
        $result = ['instruments' => 0, 'bars' => 0, 'skipped' => 0, 'failed' => 0];

        foreach ($this->policies() as $policy) {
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

            foreach ($this->instrumentsFor($policy) as $instrument) {
                if (! $this->declares($instrument->id, 'bars')) {
                    $result['skipped']++;

                    continue;
                }

                $result['instruments']++;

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

                $mapping = $this->providerMapping($instrument->id, $policy);
                if ($mapping === null) {
                    continue;
                }

                $result['instruments']++;

                try {
                    [$bars, $done] = $this->backfillOne($instrument, $mapping, $timeframe, $target, $asOf, $maxChunks, $dryRun);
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
        Instrument $instrument, object $mapping, Timeframe $timeframe,
        CarbonImmutable $target, CarbonImmutable $asOf, int $maxChunks, bool $dryRun,
    ): array {
        // Start from the oldest bar we hold; with none, from now — the first window then doubles as
        // a cold start and the walk proceeds backwards from there.
        $cursor = $this->earliestBar($instrument->id, $timeframe) ?? $asOf;
        $written = 0;

        for ($chunk = 0; $chunk < $maxChunks; $chunk++) {
            if ($cursor->lessThanOrEqualTo($target)) {
                return [$written, true];
            }

            $windowTo = $cursor;
            $windowFrom = $windowTo->subDays(self::BACKFILL_CHUNK_DAYS);
            if ($windowFrom->lessThan($target)) {
                $windowFrom = $target;
            }

            $candles = $this->smartApi->candlesForToken(
                (string) $mapping->provider_segment,
                (string) $mapping->provider_token,
                $windowFrom,
                $windowTo,
                $timeframe,
            );

            if ($candles === []) {
                // A silent window is normal deep in history (holidays, pre-listing). Keep walking
                // rather than concluding the series has ended, but stop advancing the cursor past
                // the target so the loop still terminates.
                $cursor = $windowFrom;

                continue;
            }

            if (! $dryRun) {
                $rejected = 0;
                $bars = [];
                foreach ($candles as $candle) {
                    $bars[] = new Bar(
                        ts: $candle->timestamp->utc(),
                        open: (float) $candle->open, high: (float) $candle->high,
                        low: (float) $candle->low, close: (float) $candle->close,
                        volume: ($v = $this->volume($candle->volume, $rejected)) === null ? null : (float) $v,
                        oi: null,
                    );
                }

                $write = $this->writer->write(
                    $instrument,
                    $this->granularityFor($timeframe),
                    (string) $mapping->provider,
                    BarGrade::ObservedPrimary,
                    $bars,
                );

                if ($write->hasConflicts()) {
                    Log::warning('Canonical bar conflict refused during backfill', [
                        'instrument_id' => $instrument->id,
                        'conflicts' => count($write->conflicts),
                        'first' => $write->conflicts[0]->describe(),
                    ]);
                }
            }

            $written += count($candles);
            $cursor = $windowFrom;
        }

        return [$written, $cursor->lessThanOrEqualTo($target)];
    }

    private function syncOne(
        Instrument $instrument, object $policy, Timeframe $timeframe,
        CarbonImmutable $asOf, bool $dryRun
    ): int {
        $mapping = $this->providerMapping($instrument->id, $policy);
        if ($mapping === null) {
            return 0;   // no provider can serve this instrument — absence, not failure
        }

        $from = $this->watermark($instrument->id, $timeframe)
            ?->subMinutes(self::OVERLAP_MINUTES)
            ?? $asOf->subDays(min(self::COLD_START_DAYS, $policy->history_depth_days ?? self::COLD_START_DAYS));

        if ($from->gte($asOf)) {
            return 0;   // already current
        }

        $candles = $this->smartApi->candlesForToken(
            (string) $mapping->provider_segment,
            (string) $mapping->provider_token,
            $from,
            $asOf,
            $timeframe,
        );

        if ($candles === [] || $dryRun) {
            return count($candles);
        }

        $bars = [];
        $rejected = 0;
        foreach ($candles as $candle) {
            $bars[] = new Bar(
                // ->utc() is load-bearing: SmartAPI timestamps carry +05:30 and must be CONVERTED,
                // not relabelled. Storing the wall clock is what broke cross-store joins before.
                ts: $candle->timestamp->utc(),
                open: (float) $candle->open,
                high: (float) $candle->high,
                low: (float) $candle->low,
                close: (float) $candle->close,
                volume: ($v = $this->volume($candle->volume, $rejected)) === null ? null : (float) $v,
                oi: null,   // getCandleData carries no OI — that is the quote poll's job
            );
        }

        // One aggregate line per instrument, never per row — a per-row warning is how laravel.log
        // reached 17 MB the last time a per-minute job logged a recurring condition.
        if ($rejected > 0) {
            Log::warning('Rejected implausible volume from provider', [
                'instrument_id' => $instrument->id,
                'canonical_key' => $instrument->canonical_key,
                'provider' => $mapping->provider,
                'bars_affected' => $rejected,
            ]);
        }

        // Live capture and historical backfill go through the SAME canonical writer. This service
        // used to carry its own upsert, which made it a second definition of "what a duplicate is"
        // and — worse — a last-write-wins path: the overlap window re-fetches trailing bars, so a
        // provider restatement would silently overwrite a stored bar with no record that the two
        // ever disagreed. BarWriter collapses identical bars and REFUSES conflicting ones.
        $result = $this->writer->write(
            $instrument,
            $this->granularityFor($timeframe),
            (string) $mapping->provider,
            BarGrade::ObservedPrimary,
            $bars,
        );

        if ($result->hasConflicts()) {
            Log::warning('Canonical bar conflict refused during live sync', [
                'instrument_id' => $instrument->id,
                'canonical_key' => $instrument->canonical_key,
                'provider' => $mapping->provider,
                'conflicts' => count($result->conflicts),
                'first' => $result->conflicts[0]->describe(),
            ]);
        }

        return $result->counts->fetched;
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

    /** @return \Illuminate\Support\Collection<int, object> */
    private function policies(): \Illuminate\Support\Collection
    {
        return $this->collection->activePolicies(ActiveCollectionCatalog::FACT_BARS);
    }

    /** @return \Illuminate\Support\Collection<int, Instrument> */
    private function instrumentsFor(object $policy): \Illuminate\Support\Collection
    {
        return Instrument::query()
            ->where('is_active', true)
            ->when(
                $policy->scope_type === 'product',
                fn ($q) => $q->where('product_id', $policy->scope_id),
                fn ($q) => $q->whereKey($policy->scope_id),
            )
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
