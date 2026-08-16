<?php

namespace App\Domain\MarketData\Structure\Detection;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\Services\CandleResampler;
use App\Domain\MarketData\MarketServices\PriceBasisResolver;
use App\Domain\MarketData\Time\MarketClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The only component that reads raw candles (docs/smc-engine-clasic/02). Turns the canonical bar
 * store into a uniform, ordered bar stream for one (symbol, timeframe): contiguous integer index,
 * a datetime `ts`, and open/high/low/close. The engine works entirely off this stream; no detector
 * or consumer touches a candle table.
 *
 * Reads `instrument_bars` — the canonical market history. It used to read `market_candles`, which
 * is retired: frozen since 2026-08-05, carrying a drifted second timestamp and a `'front'`
 * pseudo-instrument identity the architecture forbids. That store is not a fallback here. A series
 * canonical does not hold returns EMPTY, because a missing series is a data-population problem to
 * be fixed by populating canonical — never by the reader looking somewhere else.
 *
 * ONE grain is stored. `instrument_bars` holds m1; every higher timeframe is derived on read via
 * {@see CandleResampler}, which is the existing aggregation architecture and is pure. Nothing is
 * written back: a derived m15 series is a projection of m1, and storing it would create a second
 * copy that can disagree with its own source.
 *
 * Timestamps stay UTC, as stored. That is what makes Structure and PointInTimeMarketData/Replay
 * agree about what the market did — two components reading one history in two timezones eventually
 * disagree about which bar a fact formed on. Session-day bucketing is unaffected: every venue this
 * system tracks opens and closes inside one UTC date.
 *
 * Index is the ordinal within the returned window — deterministic for a fixed window, which is what
 * fact ids hash on. Backfill a stable window (or the full series) so re-runs are idempotent.
 */
final class BarNormalizer
{
    /** Bucket size in minutes per timeframe token. m1 is the stored grain and needs no resampling. */
    private const MINUTES = ['m1' => 1, 'm3' => 3, 'm5' => 5, 'm15' => 15, 'm30' => 30, 'h1' => 60, 'h4' => 240, 'd1' => 1440];

    public function __construct(
        private readonly PriceBasisResolver $basis,
        private readonly CandleResampler $resampler,
        private readonly MarketClock $clock,
    ) {}

    /**
     * @return array<int,array{index:int,ts:string,open:float,high:float,low:float,close:float}>
     */
    public function load(string $symbol, string $timeframe, ?string $from = null, ?string $to = null, ?int $limit = null): array
    {
        $bars = $this->canonical($symbol, $timeframe, $from, $to);

        // Applied AFTER resampling, so `limit` means "this many bars of the requested timeframe"
        // rather than of the m1 source.
        if ($limit !== null && count($bars) > $limit) {
            $bars = array_slice($bars, 0, $limit);
        }

        return $this->index($bars);
    }

    /** The most recent $limit bars (for a bounded backfill / the validation overlay window). */
    public function loadRecent(string $symbol, string $timeframe, int $limit): array
    {
        $minutes = self::MINUTES[$timeframe] ?? 1;

        // Read only the m1 tail needed to build $limit output bars. The multiplier is slack for
        // non-continuous sessions: a trading day is not $minutes * $limit contiguous minutes, so a
        // tight window would come up short on exactly the timeframes that matter most (h4, d1).
        $sourceRows = $minutes === 1 ? $limit : $limit * $minutes * 2;

        $bars = $this->canonicalTail($symbol, $sourceRows);
        $bars = $minutes === 1 ? $bars : $this->resampler->resample($bars, $minutes);

        if (count($bars) > $limit) {
            $bars = array_slice($bars, -$limit);
        }

        return $this->index($bars);
    }

    /**
     * The latest close for a symbol, from the canonical grain.
     *
     * Exists so read models never reach past this class to a candle table — the "only component
     * that reads raw candles" rule is what kept the retired store reachable from exactly one place,
     * and is what makes retiring the next one a single-file change.
     */
    public function latestClose(string $symbol): ?float
    {
        $id = $this->instrumentId($symbol);

        if ($id === null) {
            return null;
        }

        $close = DB::table('instrument_bars')
            ->where('instrument_id', $id)
            ->where('granularity', 'm1')
            ->orderByDesc('ts_utc')
            ->value('close');

        return $close !== null ? (float) $close : null;
    }

    /**
     * Did price trade into [$bottom, $top] at any point after $since?
     *
     * Asked at the m1 grain regardless of the caller's timeframe: a zone touched by any minute is
     * touched, and the finest grain is the most accurate answer. An indexed existence check, so it
     * stays cheap enough to call per rendered zone.
     */
    public function touchedSince(string $symbol, string $since, float $bottom, float $top): bool
    {
        $id = $this->instrumentId($symbol);

        if ($id === null) {
            return false;
        }

        return DB::table('instrument_bars')
            ->where('instrument_id', $id)
            ->where('granularity', 'm1')
            ->where('ts_utc', '>', $since)
            ->where('low', '<=', $top)
            ->where('high', '>=', $bottom)
            ->exists();
    }

    /**
     * Canonical m1 for the window, resampled to the requested timeframe.
     *
     * @return Bar[]
     */
    private function canonical(string $symbol, string $timeframe, ?string $from, ?string $to): array
    {
        $id = $this->instrumentId($symbol);

        if ($id === null) {
            return [];
        }

        $rows = DB::table('instrument_bars')
            ->where('instrument_id', $id)
            ->where('granularity', 'm1')
            ->when($from !== null, fn ($q) => $q->where('ts_utc', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('ts_utc', '<=', $to))
            ->orderBy('ts_utc')
            ->get(['ts_utc', 'open', 'high', 'low', 'close', 'volume', 'open_interest']);

        $bars = $this->toBars($rows);
        $minutes = self::MINUTES[$timeframe] ?? 1;

        return $minutes === 1 ? $bars : $this->resampler->resample($bars, $minutes);
    }

    /** @return Bar[] the newest $rows m1 bars, ascending */
    private function canonicalTail(string $symbol, int $rows): array
    {
        $id = $this->instrumentId($symbol);

        if ($id === null) {
            return [];
        }

        $found = DB::table('instrument_bars')
            ->where('instrument_id', $id)
            ->where('granularity', 'm1')
            ->orderByDesc('ts_utc')
            ->limit(max(1, $rows))
            ->get(['ts_utc', 'open', 'high', 'low', 'close', 'volume', 'open_interest'])
            ->reverse()
            ->values();

        return $this->toBars($found);
    }

    /**
     * Structure addresses series by SYMBOL; the canonical store addresses them by instrument id.
     *
     * Resolution goes through {@see PriceBasisResolver}, so WHICH series a symbol means is the
     * declared analytical basis rather than whatever instrument happens to hold data. A symbol
     * declared `index` with no index bars resolves to the index and reads empty — it never
     * silently becomes the front-month future.
     *
     * The as-of instant comes from the bound market context, never the clock: front month is a
     * role that moves, so replaying June must resolve June's contract, not today's.
     */
    private function instrumentId(string $symbol): ?int
    {
        return $this->basis->resolve($symbol, $this->clock->instant())?->id;
    }

    /**
     * @param  \Illuminate\Support\Collection<int,object>  $rows
     * @return Bar[]
     */
    private function toBars($rows): array
    {
        return $rows->map(fn ($r) => new Bar(
            ts: CarbonImmutable::parse($r->ts_utc, 'UTC'),
            open: (float) $r->open,
            high: (float) $r->high,
            low: (float) $r->low,
            close: (float) $r->close,
            volume: $r->volume !== null ? (float) $r->volume : null,
            oi: $r->open_interest !== null ? (float) $r->open_interest : null,
        ))->all();
    }

    /**
     * @param  Bar[]  $bars
     * @return array<int,array{index:int,ts:string,open:float,high:float,low:float,close:float}>
     */
    private function index(array $bars): array
    {
        $out = [];
        $i = 0;
        foreach ($bars as $bar) {
            $out[] = [
                'index' => $i++,
                'ts' => $bar->ts->toDateTimeString(),
                'open' => $bar->open,
                'high' => $bar->high,
                'low' => $bar->low,
                'close' => $bar->close,
            ];
        }

        return $out;
    }
}
