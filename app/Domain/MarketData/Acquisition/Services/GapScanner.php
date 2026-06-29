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
    /** Bars may fall a hair short of the ceil()-ed expected (boundary rounding); tolerate a few. */
    public const COMPLETE_TOLERANCE = 3;

    public function __construct(private readonly TradingCalendar $calendar) {}

    /** A session is complete when it holds (about) its expected bar count (>= at least one bar). */
    public function isComplete(int $actual, int $expected): bool
    {
        return $actual >= max(1, $expected - self::COMPLETE_TOLERANCE);
    }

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

        $expectedByDay = $this->calendar->expectedBarsByDay($segmentId, $from, $to, $granularity);
        $perDay = $this->storedPerDay($entry, $granularity, $from, $to);
        $existing = DataGap::query()
            ->where('instrument_id', $entry->instrument_id)->where('timeframe', $entry->timeframe)
            ->where('provider', $entry->provider)->get()->keyBy(fn (DataGap $g) => $g->gap_date->toDateString());

        $now = CarbonImmutable::now();
        $open = 0;
        $filled = 0;

        // Single completeness pass: a session is complete when it holds (about) its expected bars.
        // Incomplete → missing_session (no bars) or partial_session (some, but short on minutes).
        foreach ($expectedByDay as $day => $expected) {
            $actual = (int) ($perDay[$day] ?? 0);
            $gap = $existing->get($day);

            if ($this->isComplete($actual, $expected)) {
                if ($gap !== null && in_array($gap->status, [DataGap::STATUS_OPEN, DataGap::STATUS_REPAIRING], true)) {
                    $gap->update(['status' => DataGap::STATUS_FILLED, 'actual_bars' => $actual, 'resolved_at' => $now]);
                    $filled++;
                }

                continue;
            }

            if ($gap !== null && $gap->status === DataGap::STATUS_UNFILLABLE) {
                continue; // known unsourceable (e.g. a genuinely short session) — don't churn
            }

            ($gap ?? new DataGap)->fill([
                'instrument_id' => $entry->instrument_id, 'timeframe' => $entry->timeframe,
                'provider' => $entry->provider, 'gap_date' => $day,
                'reason' => $actual === 0 ? 'missing_session' : 'partial_session',
                'status' => DataGap::STATUS_OPEN, 'expected_bars' => $expected, 'actual_bars' => $actual,
                'detected_at' => $gap->detected_at ?? $now,
            ])->save();
            $open++;
        }

        return ['scanned' => count($expectedByDay), 'open' => $open, 'filled' => $filled];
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
