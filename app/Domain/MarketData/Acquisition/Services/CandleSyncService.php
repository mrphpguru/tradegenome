<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\DTOs\SyncCounts;
use App\Domain\MarketData\Acquisition\Models\SyncCheckpoint;
use App\Domain\MarketData\Acquisition\Models\SyncRun;
use App\Domain\MarketData\Acquisition\Models\WatchSetEntry;
use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use Carbon\CarbonImmutable;

/**
 * The Acquisition engine — the canonical synchronization backbone. It ONLY orchestrates:
 * reads the watch_set, derives each unit's work window from its persisted checkpoint (never from
 * MAX(ts)), delegates fetch+persist to the provider-keyed {@see CandleAcquisitionRegistry} adapter,
 * advances the checkpoint per chunk (so an interrupted run resumes exactly), and records every
 * attempt as a {@see SyncRun}. No instrument-specific logic; no provider-specific logic (that lives
 * in adapters); identity resolves instruments; storage persists canonical rows.
 *
 * Work is bounded per run (maxChunksPerEntry) for flat memory — a multi-year first backfill
 * completes over repeated runs, each resuming from the checkpoint.
 */
final class CandleSyncService
{
    /** Per-request day cap by timeframe — the engine chunks the work window to these. */
    private const CHUNK_DAYS = ['m1' => 30, 'm5' => 100, 'm15' => 200, 'h1' => 400, 'd1' => 2000];

    /** A window wider than this is still a catch-up backfill; narrower is routine daily sync. */
    private const DAILY_SPAN_DAYS = 7;

    public function __construct(
        private readonly CandleAcquisitionRegistry $registry,
        private readonly ActiveCollectionCatalog $collection,
        private readonly CandleWriter $legacyWriter,
    ) {}

    /**
     * Synchronize the active watch set (optionally one instrument), bounded per entry.
     * An entry is skipped when there is no live bars collection_policy for its instrument —
     * watch_set is no longer an independent master switch.
     *
     * @return SyncRun[]
     */
    public function sync(?int $instrumentId = null, int $maxChunksPerEntry = 6): array
    {
        $entries = WatchSetEntry::query()
            ->with('instrument')
            ->where('is_active', true)
            ->when($instrumentId !== null, fn ($q) => $q->where('instrument_id', $instrumentId))
            ->orderBy('priority')
            ->get();

        $runs = [];
        foreach ($entries as $entry) {
            $instrument = $entry->instrument;
            if ($instrument === null) {
                continue;
            }
            if (! $this->collection->instrumentHasLiveBars((int) $instrument->id, $instrument->product_id !== null ? (int) $instrument->product_id : null)) {
                continue;
            }
            $runs[] = $this->syncEntry($entry, max(1, $maxChunksPerEntry));
        }

        return $runs;
    }

    private function syncEntry(WatchSetEntry $entry, int $maxChunks): SyncRun
    {
        $started = CarbonImmutable::now();
        $checkpoint = SyncCheckpoint::firstOrNew([
            'instrument_id' => $entry->instrument_id,
            'timeframe' => $entry->timeframe,
            'provider' => $entry->provider,
        ]);

        $granularity = Granularity::tryFrom($entry->timeframe);
        $adapter = $this->registry->for($entry->provider);

        if ($granularity === null) {
            return $this->record($entry, $checkpoint, 'manual', null, null, SyncCounts::zero(), 'error', "unknown timeframe [{$entry->timeframe}]", $started);
        }
        if ($adapter === null) {
            return $this->record($entry, $checkpoint, 'manual', null, null, SyncCounts::zero(), 'error', "no adapter for provider [{$entry->provider}]", $started);
        }
        if (! $adapter->supports($entry->instrument, $granularity)) {
            return $this->record($entry, $checkpoint, 'manual', null, null, SyncCounts::zero(), 'error', "provider [{$entry->provider}] cannot serve this instrument", $started);
        }

        $now = CarbonImmutable::now();
        $from = $checkpoint->last_synced_ts !== null
            ? CarbonImmutable::parse($checkpoint->last_synced_ts)->subDays($entry->overlap_days) // incremental, with overlap
            : $now->subYears(max(1, $entry->history_years));                                       // first backfill
        $to = $now;
        $kind = $from->diffInDays($to) > self::DAILY_SPAN_DAYS ? 'backfill' : 'daily';

        $windows = array_slice($this->chunks($from, $to, self::CHUNK_DAYS[$entry->timeframe] ?? 30, $granularity), 0, $maxChunks);

        $checkpoint->forceFill(['status' => 'running'])->save();

        $counts = SyncCounts::zero();
        $status = 'ok';
        $error = null;
        $reached = $from;

        foreach ($windows as $window) {
            try {
                // Adapters fetch; this retired lane still persists through its own legacy writer.
                // The canonical lane persists the same bars through BarWriter instead — one port,
                // two writers, which is the whole point of the adapter returning data not rows.
                $bars = $adapter->fetch($entry->instrument, $granularity, $window);
                $counts = $counts->plus(
                    $bars === []
                        ? SyncCounts::zero()
                        : $this->legacyWriter->write($entry->instrument, $granularity, DataSource::Csv, $bars)
                );
            } catch (\Throwable $e) {
                $status = 'error';
                $error = substr($e->getMessage(), 0, 500);
                $checkpoint->forceFill(['status' => 'error', 'last_error' => $error, 'last_run_at' => CarbonImmutable::now()])->save();
                break;
            }

            // Persist progress per chunk → an interrupted run resumes exactly from here.
            $reached = $window->to->greaterThan($now) ? $now : $window->to;
            $checkpoint->forceFill([
                'last_synced_ts' => $reached,
                'backfilled_from' => $checkpoint->backfilled_from ?? $windows[0]->from,
                'last_run_at' => CarbonImmutable::now(),
                'status' => 'ok',
                'last_error' => null,
            ])->save();

            gc_collect_cycles(); // keep memory flat across a bounded backfill
        }

        if ($status === 'ok' && $counts->fetched === 0) {
            $status = 'empty';
        }

        return $this->record($entry, $checkpoint, $kind, $from, $reached, $counts, $status, $error, $started);
    }

    /**
     * Split [from, to] into ≤chunkDays windows (inclusive, non-overlapping).
     *
     * @return TimeWindow[]
     */
    private function chunks(CarbonImmutable $from, CarbonImmutable $to, int $chunkDays, Granularity $granularity): array
    {
        $windows = [];
        $cursor = $from;
        while ($cursor->lessThanOrEqualTo($to)) {
            $end = $cursor->addDays($chunkDays - 1);
            $windows[] = new TimeWindow($cursor, $end->greaterThan($to) ? $to : $end, $granularity);
            $cursor = $end->addDay();
        }

        return $windows;
    }

    private function record(
        WatchSetEntry $entry,
        SyncCheckpoint $checkpoint,
        string $kind,
        ?CarbonImmutable $windowFrom,
        ?CarbonImmutable $windowTo,
        SyncCounts $counts,
        string $status,
        ?string $error,
        CarbonImmutable $started,
    ): SyncRun {
        if ($checkpoint->exists && in_array($status, ['error'], true) === false) {
            // keep checkpoint as last advanced; for clean "no work" entries ensure it persists
            $checkpoint->save();
        }

        $finished = CarbonImmutable::now();

        return SyncRun::create([
            'instrument_id' => $entry->instrument_id,
            'timeframe' => $entry->timeframe,
            'provider' => $entry->provider,
            'kind' => $kind,
            'window_from' => $windowFrom,
            'window_to' => $windowTo,
            'rows_fetched' => $counts->fetched,
            'rows_inserted' => $counts->inserted,
            'rows_updated' => $counts->updated,
            'duplicates' => $counts->updated,
            'status' => $status,
            'error' => $error,
            'started_at' => $started,
            'finished_at' => $finished,
            'duration_ms' => (int) $started->diffInMilliseconds($finished),
        ]);
    }
}
