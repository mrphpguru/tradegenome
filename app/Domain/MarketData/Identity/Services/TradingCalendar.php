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
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('date')
            ->pluck('date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
            ->all();
    }

    public function isTradingDay(int $segmentId, CarbonImmutable $date): bool
    {
        $row = $this->day($segmentId, $date);

        // Unknown (outside the bootstrapped range) → weekday heuristic, flagged by absence
        // of a row. Authoritative answer requires a calendar row.
        return $row?->is_trading_day ?? ! $date->isWeekend();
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
