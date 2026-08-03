<?php

namespace App\Domain\MarketData\Acquisition\Services;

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

    public function __construct(private readonly SmartApiMarketDataProvider $smartApi) {}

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

        $rows = [];
        $rejected = 0;
        foreach ($candles as $candle) {
            $volume = $this->volume($candle->volume, $rejected);

            $rows[] = [
                'instrument_id' => $instrument->id,
                'granularity' => $timeframe->value,
                // ->utc() is load-bearing: SmartAPI timestamps carry +05:30 and must be CONVERTED,
                // not relabelled. Storing the wall clock is what broke cross-store joins before.
                'ts_utc' => $candle->timestamp->utc()->format('Y-m-d H:i:s'),
                'open' => $candle->open, 'high' => $candle->high,
                'low' => $candle->low, 'close' => $candle->close,
                'volume' => $volume,
                'open_interest' => null,   // getCandleData carries no OI — that is the quote poll's job
                'provider' => $mapping->provider,
                'grade' => 0,
                'revision' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ];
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

        // upsert, not insert: the overlap window deliberately re-fetches the trailing bars so a bar
        // that was still forming when last seen is corrected rather than duplicated.
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('instrument_bars')->upsert(
                $chunk,
                ['instrument_id', 'granularity', 'ts_utc'],
                ['open', 'high', 'low', 'close', 'volume', 'provider', 'updated_at']
            );
        }

        return count($rows);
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
        return DB::table('collection_policies')
            ->where('fact_type', 'bars')
            ->where('is_active', true)
            ->where('live_enabled', true)
            ->get();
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
        $max = DB::table('instrument_bars')
            ->where('instrument_id', $instrumentId)
            ->where('granularity', $timeframe->value)
            ->max('ts_utc');

        return $max !== null ? CarbonImmutable::parse($max, 'UTC') : null;
    }
}
