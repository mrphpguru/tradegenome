<?php

namespace App\Domain\MarketData\Identity\Services;

use App\Domain\MarketData\Sessions\SessionCatalog;
use Illuminate\Support\Facades\DB;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\TradingCalendarDay;

/**
 * Derives a segment's trading calendar from observed candle dates — the generic form of the
 * one-time NSE/MCX bootstrap, so ANY new segment (e.g. BSE_IDX onboarded with Sensex) gets a
 * calendar and can self-monitor completeness. A day with data on any instrument of the segment
 * is a trading day. Idempotent. (Curated-holiday refinement is D10; this is the empirical base.)
 */
final class TradingCalendarBootstrapper
{
    public function bootstrap(ExchangeSegment $segment): int
    {
        $symbols = Instrument::query()
            ->where('exchange_segment_id', $segment->id)->with('underlying')->get()
            ->map(fn (Instrument $i) => strtoupper((string) ($i->underlying?->symbol ?? $i->symbol)))
            ->unique()->values()->all();

        if ($symbols === []) {
            return 0;
        }

        $open = $segment->session_open ? (string) $segment->session_open : SessionCatalog::defaultOpen('nse');  // doc 75
        $close = $segment->session_close ? (string) $segment->session_close : SessionCatalog::defaultClose('nse');

        $dates = DB::table('instrument_bars')  // the canonical store: a day with a bar on any instrument of the segment
            ->whereIn('instrument_id', Instrument::query()->where('exchange_segment_id', $segment->id)->pluck('id'))
            ->selectRaw('DISTINCT DATE(ts_utc) d')->orderBy('d')->pluck('d');

        foreach ($dates as $d) {
            TradingCalendarDay::updateOrCreate(
                ['exchange_segment_id' => $segment->id, 'date' => $d],
                ['is_trading_day' => true, 'session_open' => $open, 'session_close' => $close, 'source' => 'observed'],
            );
        }

        return $dates->count();
    }
}
