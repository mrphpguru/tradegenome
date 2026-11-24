<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\MarketServices\PriceBasisResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Health of 1-min bar acquisition into the CANONICAL store, shared by the admin Candle Capture
 * Monitor. For each collecting instrument it reports the last stored bar, its freshness, and how
 * much of today's session has actually been captured (actual vs expected). Read-only,
 * derive-on-read — it never writes.
 *
 * Reads `instrument_bars`. It used to read the retired `market_candles`, which made the monitor
 * report on a store frozen since 2026-08-05 — every instrument looked stale, and the bars that
 * were genuinely arriving were invisible to it.
 *
 * Both the instrument list and each session key are DERIVED (collection policies + the
 * instrument's own exchange segment) rather than listed here, so onboarding a market is enough to
 * put it under health monitoring. The previous nine-name literal meant a new market was collected
 * but never checked, and the monitor said "healthy" about a universe it did not include.
 */
final class CandleHealth
{
    /** Sync runs every minute (10-min overlapping window); an open market with nothing fresher is stale. */
    /** Store-wide counts and days held: full scans, refreshed at most this often (F51). */
    private const SLOW_CACHE_S = 600;

    public const STALE_MINUTES = 10;

    /** SmartAPI historical can trail by a bar or two; only flag a coverage hole beyond this. */
    public const GAP_TOLERANCE = 3;

    public const GRANULARITY = 'm1';

    public function __construct(
        private readonly MarketSession $session,
        private readonly ActiveCollectionCatalog $collection,
        private readonly PriceBasisResolver $basis,
    ) {}

    /**
     * name => market-hours session key, derived from what collection actually authorises.
     *
     * This used to be a nine-entry literal that had to be edited by hand whenever a market was
     * onboarded — so a new instrument was collected but never health-checked, and the monitor
     * reported "all healthy" about a universe it did not include. The session key comes from the
     * instrument's own exchange segment rather than a second lookup table.
     *
     * @return array<string, string>
     */
    private function instruments(): array
    {
        $out = [];

        foreach ($this->collection->collectingUnderlyingNames() as $name) {
            $instrument = $this->basis->resolve($name, CarbonImmutable::now('UTC'));
            $key = $this->sessionKeyFor($instrument?->exchange_segment_id);

            if ($key !== null) {
                $out[$name] = [$key, $instrument?->id];
            }
        }

        // Instruments collected by their OWN policy (the six CoinDCX markets, owner 23 Nov): shown when actually
        // collecting — a bar in the last 7 days — so a dormant experiment never reads as a failing feed.
        $since = CarbonImmutable::now('UTC')->subDays(7)->format('Y-m-d H:i:s');
        $own = DB::table('collection_policies as cp')
            ->join('instruments as i', 'i.id', '=', 'cp.scope_id')
            ->leftJoin('underlyings as u', 'u.id', '=', 'i.underlying_id')
            ->where('cp.scope_type', 'instrument')->where('cp.fact_type', 'bars')->where('cp.is_active', true)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('instrument_bars as b')->whereColumn('b.instrument_id', 'i.id')
                ->where('b.granularity', self::GRANULARITY)->where('b.ts_utc', '>=', $since))
            ->orderBy('i.id')
            ->get(['i.id', 'i.exchange_segment_id', 'u.symbol', 'i.canonical_key']);
        foreach ($own as $row) {
            $key = $this->sessionKeyFor($row->exchange_segment_id);
            if ($key !== null) {
                $out[(string) ($row->symbol ?? $row->canonical_key)] ??= [$key, (int) $row->id];
            }
        }

        return $out;
    }

    private function canonicalKey(int $instrumentId): ?string
    {
        return Cache::remember("candle-health:key:{$instrumentId}", self::SLOW_CACHE_S,
            fn () => DB::table('instruments')->where('id', $instrumentId)->value('canonical_key'));
    }

    private function sessionKeyFor(?int $segmentId): ?string
    {
        $segment = $segmentId === null ? null : DB::table('exchange_segments')->where('id', $segmentId)->value('code');

        return $this->session->sessionKeyForSegment((string) $segment);
    }

    /**
     * @return array{healthy: bool, asOf: CarbonImmutable, rows: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public function snapshot(): array
    {
        $now = CarbonImmutable::now('Asia/Kolkata');
        $problems = false;
        $rows = [];

        foreach ($this->instruments() as $name => [$sessionKey, $instrumentId]) {
            $open = $this->session->isOpen($sessionKey, $now);
            // "today" in the session's own time zone (IST for Indian venues, UTC for CoinDCX)
            $todayStart = $now->setTimezone($this->session->hours($sessionKey)['timezone'] ?? 'Asia/Kolkata')->startOfDay();

            $bars = fn () => DB::table('instrument_bars')
                ->where('instrument_id', $instrumentId)
                ->where('granularity', self::GRANULARITY);

            $lastTs = $instrumentId === null ? null : $bars()->max('ts_utc');
            $lastAt = $lastTs ? CarbonImmutable::parse($lastTs, 'UTC')->timezone('Asia/Kolkata') : null;
            $age = $lastAt ? (int) abs(round($lastAt->diffInMinutes($now))) : null;

            $todayBars = $instrumentId === null ? 0 : $bars()->where('ts_utc', '>=', $todayStart->utc())->count();

            $expected = $this->session->expectedElapsedMinutes($sessionKey, $now);
            $hasExpectation = $expected !== null && $expected > 0;
            $missing = $hasExpectation ? max(0, $expected - $todayBars) : null;
            $coverage = $hasExpectation ? (float) min(1.0, $todayBars / $expected) : null;  // PHP 8.5: min() of equal 1.0 / 1 returns the int

            // days held change about once a day: counted at most every 10 minutes (a full scan, ~0.2 s each, F51)
            $retentionDays = $instrumentId === null ? 0 : (int) Cache::remember("candle-health:days:{$instrumentId}", self::SLOW_CACHE_S,
                fn () => $bars()->selectRaw('COUNT(DISTINCT DATE(ts_utc)) c')->value('c'));

            $stale = $open && ($lastTs === null || ($age !== null && $age > self::STALE_MINUTES));
            $gappy = $missing !== null && $missing > self::GAP_TOLERANCE;
            $problems = $problems || $stale || $gappy;

            $status = match (true) {
                $stale => 'stale',
                $gappy => 'gap',
                $open => 'live',
                default => 'idle',
            };

            $rows[] = [
                'name' => $name,
                'key' => $instrumentId === null ? null : $this->canonicalKey($instrumentId),
                'session' => $sessionKey,
                'open' => $open,
                'holiday' => $sessionKey === null ? null : $this->session->holidayName($sessionKey, $now),
                'lastAt' => $lastAt,
                'age' => $age,
                'todayBars' => $todayBars,
                'expected' => $expected,
                'missing' => $missing,
                'coverage' => $coverage,
                'retentionDays' => $retentionDays,
                'stale' => $stale,
                'gappy' => $gappy,
                'status' => $status,
            ];
        }

        return [
            'healthy' => ! $problems,
            'asOf' => $now,
            'rows' => $rows,
            'summary' => $this->summary(),
        ];
    }

    /**
     * Store-level facts for the header strip.
     *
     * @return array{totalRows: int, m1Rows: int, instruments: int, sources: list<string>, earliest: ?CarbonImmutable, latest: ?CarbonImmutable, retentionDays: int, missingIdentity: int}
     */
    private function summary(): array
    {
        $span = DB::table('instrument_bars')->selectRaw('MIN(ts_utc) lo, MAX(ts_utc) hi')->first();

        // the store-wide counts are full scans of the candle table: counted at most every 10 minutes (F51)
        $slow = Cache::remember('candle-health:store', self::SLOW_CACHE_S, fn () => [
            'totalRows' => (int) DB::table('instrument_bars')->count(),
            'm1Rows' => (int) DB::table('instrument_bars')->where('granularity', self::GRANULARITY)->count(),
            'instruments' => (int) DB::table('instrument_bars')->distinct()->count('instrument_id'),
            'sources' => DB::table('instrument_bars')->distinct()->orderBy('provider')->pluck('provider')->all(),
            'retentionDays' => (int) DB::table('instrument_bars')->where('granularity', self::GRANULARITY)
                ->selectRaw('COUNT(DISTINCT DATE(ts_utc)) c')->value('c'),
        ]);

        return [
            'totalRows' => $slow['totalRows'],
            'm1Rows' => $slow['m1Rows'],
            'instruments' => $slow['instruments'],
            'sources' => $slow['sources'],
            'earliest' => $span?->lo ? CarbonImmutable::parse($span->lo, 'UTC')->timezone('Asia/Kolkata') : null,
            'latest' => $span?->hi ? CarbonImmutable::parse($span->hi, 'UTC')->timezone('Asia/Kolkata') : null,
            'retentionDays' => $slow['retentionDays'],
            // Structurally zero: instrument_id is part of the canonical store's primary key, so a
            // bar without an identity cannot be stored. Kept in the shape the header strip reads.
            'missingIdentity' => 0,
        ];
    }
}
