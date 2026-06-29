<?php

namespace App\Domain\MarketData\Identity\Services;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Identity\Models\TradingCalendarDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The trading calendar — the basis for real gap detection. "Missing" is only meaningful
 * relative to which days the market actually traded. Calendar-backed and authoritative
 * once bootstrapped (from observed candle dates + a curated holiday list, per D10).
 *
 * This is the capability the pre-P1 design literally could not express: it can name a
 * day that SHOULD have data but has none (a fully-missing session), not just a partial one.
 */
final class TradingCalendar
{
    /**
     * Trading-day dates (Y-m-d) for a segment over [from, to], from the calendar.
     *
     * @return string[]
     */
    public function tradingDays(int $segmentId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return TradingCalendarDay::query()
            ->where('exchange_segment_id', $segmentId)
            ->where('is_trading_day', true)
            ->whereDate('date', '>=', $from->toDateString()) // DATE() compare — boundary-safe across MySQL/SQLite
            ->whereDate('date', '<=', $to->toDateString())
            ->orderBy('date')
            ->pluck('date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
            ->all();
    }

    /**
     * Expected bar count per trading day over a range, in ONE query (avoids per-day lookups during
     * a full-history minute-completeness scan). Date(Y-m-d) => expected bars for that session.
     *
     * @return array<string,int>
     */
    public function expectedBarsByDay(int $segmentId, CarbonImmutable $from, CarbonImmutable $to, Granularity $granularity): array
    {
        $bar = $granularity->barLengthMinutes();
        $rows = TradingCalendarDay::query()
            ->where('exchange_segment_id', $segmentId)->where('is_trading_day', true)
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->orderBy('date')->get(['date', 'session_open', 'session_close']);

        $out = [];
        foreach ($rows as $row) {
            $date = CarbonImmutable::parse($row->date)->toDateString();
            if ($bar === null || $bar <= 0 || $row->session_open === null || $row->session_close === null) {
                $out[$date] = 1;

                continue;
            }
            $minutes = CarbonImmutable::createFromFormat('H:i:s', (string) $row->session_open)
                ->diffInMinutes(CarbonImmutable::createFromFormat('H:i:s', (string) $row->session_close));
            $out[$date] = max(1, (int) ceil($minutes / $bar));
        }

        return $out;
    }

    public function isTradingDay(int $segmentId, CarbonImmutable $date): bool
    {
        $row = $this->day($segmentId, $date);
        if ($row !== null) {
            return $row->is_trading_day;
        }

        // No row. Within the observed range, absence is authoritative: the market did not
        // trade that day — a holiday (e.g. NSE 2026-06-26) or a weekend. This is segment-aware
        // by construction: the same Friday is a trading day on MCX and not on NSE. Only BEYOND
        // the known range (future / unbootstrapped) do we fall back to a weekday guess.
        // (Edge: a holiday falling after the last observed trading day can't be distinguished
        //  from "not captured yet" without a curated holiday list — see D10.)
        [$min, $max] = $this->range($segmentId);
        if ($min !== null && $date->gte($min) && $date->lte($max)) {
            return false;
        }

        return ! $date->isWeekend();
    }

    /**
     * Observed trading-day range for a segment (min/max is_trading_day=true date).
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function range(int $segmentId): array
    {
        $agg = TradingCalendarDay::query()
            ->where('exchange_segment_id', $segmentId)
            ->where('is_trading_day', true)
            ->selectRaw('MIN(date) lo, MAX(date) hi')
            ->first();

        return [
            $agg?->lo ? CarbonImmutable::parse($agg->lo) : null,
            $agg?->hi ? CarbonImmutable::parse($agg->hi) : null,
        ];
    }

    /** Session window [open, close] for a day, falling back to the segment default. */
    public function sessionWindow(int $segmentId, CarbonImmutable $date): ?array
    {
        $row = $this->day($segmentId, $date);
        if ($row === null) {
            return null;
        }
        if ($row->session_open === null || $row->session_close === null) {
            return null;
        }

        return [(string) $row->session_open, (string) $row->session_close];
    }

    /** Expected bar count for a session at a granularity (session minutes ÷ bar length). */
    public function expectedBarCount(int $segmentId, CarbonImmutable $date, Granularity $granularity): int
    {
        $window = $this->sessionWindow($segmentId, $date);
        $bar = $granularity->barLengthMinutes();
        if ($window === null || $bar === null || $bar <= 0) {
            return 1;
        }

        $minutes = CarbonImmutable::createFromFormat('H:i:s', $window[0])
            ->diffInMinutes(CarbonImmutable::createFromFormat('H:i:s', $window[1]));

        return max(1, (int) ceil($minutes / $bar));
    }

    /**
     * The C3 capability: trading days the calendar says should exist but that have NO data.
     *
     * @param  string[]  $datesWithData  Y-m-d dates that have at least one stored bar.
     * @return string[]  Y-m-d trading days entirely missing from the data.
     */
    public function missingTradingDays(int $segmentId, CarbonImmutable $from, CarbonImmutable $to, array $datesWithData): array
    {
        $have = array_flip($datesWithData);

        return array_values(array_filter(
            $this->tradingDays($segmentId, $from, $to),
            fn (string $d) => ! isset($have[$d]),
        ));
    }

    private function day(int $segmentId, CarbonImmutable $date): ?TradingCalendarDay
    {
        return TradingCalendarDay::query()
            ->where('exchange_segment_id', $segmentId)
            ->whereDate('date', $date->toDateString())
            ->first();
    }
}
