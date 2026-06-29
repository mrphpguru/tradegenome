<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Acquisition\DTOs\DataHealthRow;
use App\Domain\MarketData\Acquisition\Models\DataGap;
use App\Domain\MarketData\Acquisition\Models\SyncCheckpoint;
use App\Domain\MarketData\Acquisition\Models\SyncRun;
use App\Domain\MarketData\Acquisition\Models\WatchSetEntry;
use App\Domain\MarketData\Identity\Services\TradingCalendar;
use Carbon\CarbonImmutable;

/**
 * The platform's self-monitoring read model: one {@see DataHealthRow} per active sync unit,
 * derived from the calendar + stored candles + checkpoints + runs + gaps. Read-only; no writes.
 * This is how TradeGenome always knows what data should exist, what exists, what's missing,
 * what's repairable, and what can't be sourced.
 */
final class DataHealthReport
{
    /** A unit synced longer ago than this (in days) is "stale". */
    private const STALE_DAYS = 3;

    public function __construct(private readonly TradingCalendar $calendar) {}

    /** @return DataHealthRow[] */
    public function forAll(): array
    {
        $rows = [];
        foreach (WatchSetEntry::with('instrument.underlying')->where('is_active', true)->orderBy('priority')->get() as $entry) {
            $rows[] = $this->row($entry);
        }

        return $rows;
    }

    private function row(WatchSetEntry $entry): DataHealthRow
    {
        $instrument = $entry->instrument;
        $segmentId = (int) $instrument->exchange_segment_id;
        $key = strtoupper((string) ($instrument->underlying?->symbol ?? $instrument->symbol));
        $granularity = Granularity::tryFrom($entry->timeframe);

        $agg = MarketCandle::query()
            ->where('instrument', $key)->where('granularity', $entry->timeframe)
            ->selectRaw('COUNT(*) n, MIN(ts) lo, MAX(ts) hi, COUNT(DISTINCT DATE(ts)) days')
            ->first();
        $present = (int) ($agg->days ?? 0);
        $start = $agg->lo ? CarbonImmutable::parse($agg->lo) : null;
        $end = $agg->hi ? CarbonImmutable::parse($agg->hi) : null;

        $expectedByDay = ($start && $end && $granularity) ? $this->calendar->expectedBarsByDay($segmentId, $start, $end, $granularity) : [];
        $expected = count($expectedByDay);
        $completeness = $expected > 0 ? floor(min(100, $present / $expected * 100) * 100) / 100 : 0.0;
        $missingBars = max(0, array_sum($expectedByDay) - (int) ($agg->n ?? 0)); // total expected − stored ("missing minutes" for m1)

        $checkpoint = SyncCheckpoint::query()
            ->where('instrument_id', $entry->instrument_id)->where('timeframe', $entry->timeframe)
            ->where('provider', $entry->provider)->first();

        $gapCounts = DataGap::query()
            ->where('instrument_id', $entry->instrument_id)->where('timeframe', $entry->timeframe)
            ->where('provider', $entry->provider)
            ->selectRaw("SUM(status='open') o, SUM(status='filled') f, SUM(status='unfillable') u")
            ->first();
        $openGaps = (int) ($gapCounts->o ?? 0);

        $lastOk = SyncRun::query()
            ->where('instrument_id', $entry->instrument_id)->where('timeframe', $entry->timeframe)
            ->where('provider', $entry->provider)->where('status', 'ok')
            ->latest('finished_at')->value('finished_at');

        return new DataHealthRow(
            instrument: $key,
            timeframe: $entry->timeframe,
            provider: $entry->provider,
            coverageStart: $start?->toDateString(),
            coverageEnd: $end?->toDateString(),
            expectedSessions: $expected,
            presentSessions: $present,
            missingSessions: max(0, $expected - $present),
            missingBars: $missingBars,
            completenessPct: $completeness,
            lastSyncedTs: $checkpoint?->last_synced_ts?->toDateTimeString(),
            checkpointStatus: $checkpoint?->status ?? 'none',
            openGaps: $openGaps,
            filledGaps: (int) ($gapCounts->f ?? 0),
            unfillableGaps: (int) ($gapCounts->u ?? 0),
            lastSuccessfulSyncAt: $lastOk ? CarbonImmutable::parse($lastOk)->toDateTimeString() : null,
            health: $this->health($openGaps, max(0, $expected - $present), $lastOk),
        );
    }

    private function health(int $openGaps, int $missingSessions, ?string $lastOk): string
    {
        if ($openGaps > 0 || $missingSessions > 0) {
            return 'incomplete'; // sessions the calendar expects are absent from the stored span
        }
        if ($lastOk === null || CarbonImmutable::parse($lastOk)->diffInDays(CarbonImmutable::now()) > self::STALE_DAYS) {
            return 'stale';
        }

        return 'healthy';
    }
}
