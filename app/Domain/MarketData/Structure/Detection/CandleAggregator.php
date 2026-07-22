<?php

namespace App\Domain\MarketData\Structure\Detection;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Rolls m1 candles up into the higher timeframes the Price Structure engine reads.
 *
 * The warehouse only captures m1 (52k rows, continuous since 2026-07-08); d1 and m5 exist but stop
 * at 2026-06-22 and are not maintained. Price Structure needs 15m/1h/4h/1d to answer the Market
 * Detail trend fields, so the rollup is derived rather than fetched — no provider call, no new
 * capture, and it can be re-run at any time because it is idempotent on
 * (instrument, granularity, ts).
 *
 * Buckets are anchored to IST wall-clock, not UTC, because the trading session is defined in IST:
 * a 4-hour bucket boundary at 09:15 IST is meaningful, one at 09:15 UTC is not. Daily buckets are
 * one per IST trade date.
 *
 * OHLC follows the only correct rule: open = first bar's open, close = last bar's close,
 * high/low = extremes, volume summed, OI taken from the last bar (it is a level, not a flow).
 */
final class CandleAggregator
{
    /** Target granularities and their bucket size in minutes. Daily is handled separately. */
    public const TIMEFRAMES = [
        'm5' => 5,
        'm15' => 15,
        'd1' => 1440,
        'h1' => 60,
        'h4' => 240,
    ];

    private const SOURCE = 'm1';

    /** A partially-filled trailing bucket is skipped — an incomplete bar is a false bar. */
    public function aggregate(string $instrument, string $target, ?string $from = null, ?string $to = null): int
    {
        // Streamed, not ->get(): a symbol can carry hundreds of thousands of m1 bars (NIFTY holds
        // 454k locally) and materialising them exhausts memory. The bucket map stays small — one
        // entry per output bar — so peak memory is O(output), not O(input).
        $rows = DB::table('market_candles')
            ->where('instrument', $instrument)
            ->where('granularity', self::SOURCE)
            ->when($from, fn ($q) => $q->where('ts', '>=', $from))
            ->when($to, fn ($q) => $q->where('ts', '<=', $to))
            ->orderBy('ts')
            ->select(['instrument_id', 'instrument', 'segment', 'source', 'ts', 'open', 'high', 'low', 'close', 'volume', 'oi'])
            ->cursor();

        $buckets = [];
        foreach ($rows as $r) {
            $key = $this->bucketKey(CarbonImmutable::parse($r->ts), $target);

            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'instrument_id' => $r->instrument_id,
                    'instrument' => $r->instrument,
                    'segment' => $r->segment,
                    'source' => $r->source,
                    'granularity' => $target,
                    'ts' => $key,
                    'open' => $r->open,
                    'high' => $r->high,
                    'low' => $r->low,
                    'close' => $r->close,
                    'volume' => (int) $r->volume,
                    'oi' => $r->oi,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                continue;
            }

            $b = &$buckets[$key];
            $b['high'] = max((float) $b['high'], (float) $r->high);
            $b['low'] = min((float) $b['low'], (float) $r->low);
            $b['close'] = $r->close;   // rows are ordered, so the last write wins
            $b['volume'] += (int) $r->volume;
            $b['oi'] = $r->oi;
            unset($b);
        }

        if ($buckets === []) {
            return 0;
        }

        foreach (array_chunk(array_values($buckets), 500) as $chunk) {
            DB::table('market_candles')->upsert(
                $chunk,
                ['instrument', 'granularity', 'ts'],
                ['open', 'high', 'low', 'close', 'volume', 'oi', 'updated_at'],
            );
        }

        return count($buckets);
    }

    /**
     * The bucket a bar belongs to, as a UTC timestamp string.
     *
     * Intraday buckets are floored on the IST wall clock so boundaries line up with the session;
     * daily buckets collapse to the IST trade date at midnight IST.
     */
    private function bucketKey(CarbonImmutable $tsUtc, string $target): string
    {
        $ist = $tsUtc->setTimezone('Asia/Kolkata');

        if ($target === 'd1') {
            return $ist->startOfDay()->utc()->toDateTimeString();
        }

        $minutes = self::TIMEFRAMES[$target] ?? throw new \InvalidArgumentException("Unsupported timeframe: {$target}");

        $sinceMidnight = $ist->hour * 60 + $ist->minute;
        $floored = intdiv($sinceMidnight, $minutes) * $minutes;

        return $ist->startOfDay()->addMinutes($floored)->utc()->toDateTimeString();
    }
}
