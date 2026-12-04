<?php

namespace App\Domain\MarketData\Identity\Services;

use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\TradingCalendarDay;
use App\Domain\MarketData\Sessions\SessionCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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

    /**
     * The segment's calendar over [from, to] from the evidence (doc 103 N3 / D-N1, owner 4 Dec 2026), one row per
     * weekday and per special session, never guessing:
     *   a catalog special session (config/sessions.json markets.<venue>.special_sessions: muhurat, special Saturdays)
     *       → a trading day with ITS open / close, special_session = true (the catalog is authoritative for these dates);
     *   a weekend without one → no row (absence = closed);
     *   a weekday that already has a row → left as it is (the calendar keeper's later evidence wins), EXCEPT a holiday
     *       row on a day with bars, which is corrected to a trading day (bars are the strongest evidence);
     *   a weekday with bars of the segment → a trading day, default hours, source observed;
     *   a weekday without bars but with a bhavcopy capture of the segment's underlyings → a trading day with a data
     *       gap (source bhavcopy; listed in `gaps`), never a holiday;
     *   a weekday with neither → a holiday (source no-data).
     * Session times are never taken from a day's first / last bar: pre-open minutes (stored since Jul 2026) and data
     * gaps would turn into wrong sessions. Dates are local = UTC dates, valid for venues that trade only after 05:30
     * local (NSE 09:00-19:15 IST). `dryRun`: report, write nothing.
     *
     * @param  array<int, string>  $bhavcopyUnderlyings
     * `unknown`: weekend dates with bars that the catalog lists no special session for (its official times must be added).
     *
     * @return array{written: array<int, string>, kept: int, gaps: array<int, string>, unknown: array<int, string>}
     */
    public function history(ExchangeSegment $segment, string $venue, CarbonImmutable $from, CarbonImmutable $to,
        array $bhavcopyUnderlyings = [], bool $dryRun = false): array
    {
        $special = SessionCatalog::specialSessions($venue);
        $open = SessionCatalog::defaultOpen($venue);
        $close = SessionCatalog::defaultClose($venue);
        $lo = $from->toDateString().' 00:00:00';
        $hi = $to->addDay()->toDateString().' 00:00:00';
        $ids = Instrument::query()->where('exchange_segment_id', $segment->id)->pluck('id')->all();
        $barDays = $ids === [] ? [] : DB::table('instrument_bars')->whereIn('instrument_id', $ids)
            ->where('ts_utc', '>=', $lo)->where('ts_utc', '<', $hi)
            ->selectRaw('DISTINCT DATE(ts_utc) d')->pluck('d')->map(fn ($d) => substr((string) $d, 0, 10))->flip()->all();
        $bhavDays = $bhavcopyUnderlyings === [] ? [] : DB::table('option_chain_captures')->where('source', 'bhavcopy')
            ->whereIn('underlying', $bhavcopyUnderlyings)->where('captured_at', '>=', $lo)->where('captured_at', '<', $hi)
            ->selectRaw('DISTINCT DATE(captured_at) d')->pluck('d')->map(fn ($d) => substr((string) $d, 0, 10))->flip()->all();
        $existing = TradingCalendarDay::query()->where('exchange_segment_id', $segment->id)
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())->get()
            ->keyBy(fn ($r) => CarbonImmutable::parse($r->date)->toDateString());

        $out = ['written' => [], 'kept' => 0, 'gaps' => [], 'unknown' => []];
        for ($d = $from->startOfDay(); $d->lte($to); $d = $d->addDay()) {
            $day = $d->toDateString();
            $row = $existing->get($day);
            if (isset($special[$day])) {
                $sp = $special[$day];
                $values = ['is_trading_day' => true, 'session_open' => $sp['open'].':00', 'session_close' => $sp['close'].':00',
                    'special_session' => true, 'source' => 'catalog-special'];
                if ($row === null || (bool) $row->is_trading_day !== true || (string) $row->session_open !== $values['session_open']
                    || (string) $row->session_close !== $values['session_close'] || (bool) $row->special_session !== true) {
                    $this->writeDay($segment->id, $day, $values, $dryRun);
                    $out['written'][] = "{$day} special {$sp['open']}-{$sp['close']} ({$sp['name']})";
                } else {
                    $out['kept']++;
                }

                continue;
            }
            if ($d->isWeekend()) {
                if (isset($barDays[$day])) {  // the market traded on a weekend the catalog does not list: a person adds it
                    $out['unknown'][] = $day;
                }

                continue;
            }
            if ($row !== null && ! ((bool) $row->is_trading_day === false && isset($barDays[$day]))) {
                $out['kept']++;

                continue;
            }
            if ($row !== null) {  // a holiday row on a day WITH bars: the bars win (the keeper's after-close bug, 4 Dec 2026)
                $this->writeDay($segment->id, $day, ['is_trading_day' => true, 'session_open' => $open, 'session_close' => $close,
                    'special_session' => false, 'source' => 'observed'], $dryRun);
                $out['written'][] = "{$day} trading (corrected: was a holiday from {$row->source}, but bars exist)";

                continue;
            }
            [$trading, $source] = isset($barDays[$day]) ? [true, 'observed'] : (isset($bhavDays[$day]) ? [true, 'bhavcopy'] : [false, 'no-data']);
            if ($source === 'bhavcopy') {
                $out['gaps'][] = $day;
            }
            $this->writeDay($segment->id, $day, ['is_trading_day' => $trading, 'session_open' => $open,
                'session_close' => $close, 'special_session' => false, 'source' => $source], $dryRun);
            $out['written'][] = "{$day} ".($trading ? 'trading' : 'holiday')." ({$source})";
        }

        return $out;
    }

    /** @param  array<string, mixed>  $values */
    private function writeDay(int $segmentId, string $day, array $values, bool $dryRun): void
    {
        if ($dryRun) {
            return;
        }
        // whereDate, not updateOrCreate: the date column's stored form differs by driver (SQLite keeps a time part)
        $row = TradingCalendarDay::where('exchange_segment_id', $segmentId)->whereDate('date', $day)->first();
        $row ? $row->update($values) : TradingCalendarDay::create(['exchange_segment_id' => $segmentId, 'date' => $day] + $values);
    }
}
