<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Acquisition\Models\DataGap;
use App\Domain\MarketData\Acquisition\Models\WatchSetEntry;
use App\Domain\MarketData\Identity\Services\TradingCalendar;
use Carbon\CarbonImmutable;

/**
 * Detects missing trading sessions for each sync unit: compares the trading calendar (what SHOULD
 * exist) against the stored candles (what DOES exist) over the synced range (from the checkpoint —
 * never MAX(ts)), and records open {@see DataGap}s. Re-scanning marks gaps that now have data as
 * filled, and leaves known-`unfillable` gaps alone. Calendar-driven, so weekends and holidays are
 * never reported as missing; special sessions (muhurat/budget) ARE expected (they're in the calendar).
 */
final class GapScanner
{
    public function __construct(private readonly TradingCalendar $calendar) {}

    /** @return array{scanned:int, open:int, filled:int} */
    public function scanAll(): array
    {
        $totals = ['scanned' => 0, 'open' => 0, 'filled' => 0];
        foreach (WatchSetEntry::with('instrument.underlying')->where('is_active', true)->get() as $entry) {
            foreach ($this->scan($entry) as $k => $v) {
                $totals[$k] += $v;
            }
        }

        return $totals;
    }

    /** @return array{scanned:int, open:int, filled:int} */
    public function scan(WatchSetEntry $entry): array
    {
        $granularity = Granularity::tryFrom($entry->timeframe);
        if ($granularity === null) {
            return ['scanned' => 0, 'open' => 0, 'filled' => 0];
        }

        // Gaps are measured over the COVERAGE span (the range we actually hold data across) — interior
        // missing trading days. This is data completeness (measuring stored facts), distinct from the
        // checkpoint (sync progress). No data at all → nothing to scan.
        $instrument = strtoupper((string) ($entry->instrument->underlying?->symbol ?? $entry->instrument->symbol));
        $span = MarketCandle::query()
            ->where('instrument', $instrument)->where('granularity', $granularity->value)
            ->selectRaw('MIN(ts) lo, MAX(ts) hi')->first();
        if (($span->lo ?? null) === null) {
            return ['scanned' => 0, 'open' => 0, 'filled' => 0];
        }

        $segmentId = (int) $entry->instrument->exchange_segment_id;
        $from = CarbonImmutable::parse($span->lo);
        $to = CarbonImmutable::parse($span->hi);

        $tradingDays = $this->calendar->tradingDays($segmentId, $from, $to);
        $perDay = $this->storedPerDay($entry, $granularity, $from, $to);

        $open = 0;
        foreach ($tradingDays as $day) {
            if ((int) ($perDay[$day] ?? 0) > 0) {
                continue; // session present
            }
            $gap = DataGap::firstOrNew([
                'instrument_id' => $entry->instrument_id, 'timeframe' => $entry->timeframe,
                'provider' => $entry->provider, 'gap_date' => $day,
            ]);
            if ($gap->exists && $gap->status === DataGap::STATUS_UNFILLABLE) {
                continue; // already known unfillable — don't churn it back to open
            }
            $gap->fill([
                'reason' => 'missing_session', 'status' => DataGap::STATUS_OPEN,
                'expected_bars' => $this->calendar->expectedBarCount($segmentId, CarbonImmutable::parse($day), $granularity),
                'actual_bars' => 0, 'detected_at' => $gap->detected_at ?? CarbonImmutable::now(),
            ])->save();
            $open++;
        }

        // Anything previously open that now has data → filled.
        $filled = 0;
        $reopened = DataGap::query()
            ->where('instrument_id', $entry->instrument_id)->where('timeframe', $entry->timeframe)
            ->where('provider', $entry->provider)->whereIn('status', [DataGap::STATUS_OPEN, DataGap::STATUS_REPAIRING])
            ->get();
        foreach ($reopened as $gap) {
            $count = (int) ($perDay[$gap->gap_date->toDateString()] ?? 0);
            if ($count > 0) {
                $gap->update(['status' => DataGap::STATUS_FILLED, 'actual_bars' => $count, 'resolved_at' => CarbonImmutable::now()]);
                $filled++;
            }
        }

        return ['scanned' => count($tradingDays), 'open' => $open, 'filled' => $filled];
    }

    /** @return \Illuminate\Support\Collection<string,int> date(Y-m-d) => bar count */
    private function storedPerDay(WatchSetEntry $entry, Granularity $granularity, CarbonImmutable $from, CarbonImmutable $to)
    {
        $instrument = strtoupper((string) ($entry->instrument->underlying?->symbol ?? $entry->instrument->symbol));

        return MarketCandle::query()
            ->where('instrument', $instrument)
            ->where('granularity', $granularity->value)
            ->whereBetween('ts', [$from->startOfDay(), $to->endOfDay()])
            ->selectRaw('DATE(ts) d, COUNT(*) c')
            ->groupBy('d')
            ->pluck('c', 'd');
    }
}
