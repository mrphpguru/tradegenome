<?php

namespace App\Domain\MarketData\Structure\Detection;

use App\Domain\Dataset\Models\MarketCandle;
use Illuminate\Support\Collection;

/**
 * The only component that reads raw candles (docs/smc-engine-clasic/02). Turns the MarketCandle
 * warehouse into a uniform, ordered bar stream for one (symbol, timeframe): contiguous integer index,
 * a datetime `ts`, and open/high/low/close. The engine works entirely off this stream; no detector or
 * consumer touches the candle table.
 *
 * Index is the ordinal within the returned window — deterministic for a fixed window, which is what
 * fact ids hash on. Backfill a stable window (or the full series) so re-runs are idempotent.
 */
final class BarNormalizer
{
    /**
     * @return array<int,array{index:int,ts:string,open:float,high:float,low:float,close:float}>
     */
    public function load(string $symbol, string $timeframe, ?string $from = null, ?string $to = null, ?int $limit = null): array
    {
        $rows = MarketCandle::query()
            ->where('instrument', strtoupper($symbol))
            ->where('granularity', $timeframe)
            ->when($from !== null, fn ($q) => $q->where('ts', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('ts', '<=', $to))
            ->orderBy('ts')
            ->when($limit !== null, fn ($q) => $q->limit($limit))
            ->get(['ts', 'open', 'high', 'low', 'close']);

        return $this->normalize($rows);
    }

    /** The most recent $limit bars (for a bounded backfill / the validation overlay window). */
    public function loadRecent(string $symbol, string $timeframe, int $limit): array
    {
        $rows = MarketCandle::query()
            ->where('instrument', strtoupper($symbol))
            ->where('granularity', $timeframe)
            ->orderByDesc('ts')
            ->limit($limit)
            ->get(['ts', 'open', 'high', 'low', 'close'])
            ->reverse()
            ->values();

        return $this->normalize($rows);
    }

    /** @param Collection<int,MarketCandle> $rows */
    private function normalize(Collection $rows): array
    {
        $bars = [];
        $i = 0;
        foreach ($rows as $c) {
            $bars[] = [
                'index' => $i++,
                'ts' => $c->ts->toDateTimeString(),
                'open' => (float) $c->open,
                'high' => (float) $c->high,
                'low' => (float) $c->low,
                'close' => (float) $c->close,
            ];
        }

        return $bars;
    }
}
