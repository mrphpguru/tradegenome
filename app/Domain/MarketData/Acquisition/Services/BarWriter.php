<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\DTOs\BarConflict;
use App\Domain\MarketData\Acquisition\DTOs\BarWriteResult;
use App\Domain\MarketData\Acquisition\DTOs\SyncCounts;
use App\Domain\MarketData\Acquisition\Enums\BarGrade;
use App\Domain\MarketData\Identity\Models\Instrument;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The single canonical bar writer — every bar that reaches `instrument_bars` passes through here,
 * whether it came from historical backfill or live acquisition.
 *
 * Historical and live keep their own orchestration (they page, retry and schedule differently),
 * but they MUST NOT keep their own upsert: two writers means two definitions of what a duplicate
 * is, and the table's whole guarantee is that `(instrument_id, granularity, ts_utc)` identifies
 * exactly one bar. This class is that definition, extracted rather than bolted onto an existing
 * sync so neither caller has to pretend to be the other.
 *
 * THE HARD INVARIANT — one canonical observation per instrument + granularity + UTC instant, with
 * ZERO unresolved value conflicts:
 *
 *   - IDENTICAL bars for one instant are the same fact stated twice. They collapse silently.
 *   - CONFLICTING bars for one instant are two different claims about what the market did. The
 *     writer NEVER picks a winner. It writes neither, reports both, and leaves the instant as it
 *     found it.
 *
 * A blind upsert would satisfy the uniqueness constraint while quietly destroying evidence —
 * last-write-wins is not a precedence rule, it is an accident of ordering. Resolving a conflict
 * requires an approved precedence rule applied upstream, never a default inside storage.
 *
 * BOUNDED RESTATEMENT is the one exception, and it is not an exception to the invariant so much as
 * a statement of when a bar becomes a fact at all. A bar observed while it is still forming is not
 * yet a claim about a completed minute, so replacing it is a correction rather than an overwrite.
 * Within {@see FINALIZATION_GRACE_MINUTES} of the bar's close the row is updated and `revision` is
 * incremented — the change is RECORDED, never silent. Once finalized the bar is immutable and a
 * disagreeing observation is a conflict, exactly as above.
 *
 * `provider` and `grade` are supplied by the caller and stored side by side without either
 * overriding the other — see {@see BarGrade} on why grade must not be read as a ranking.
 */
final class BarWriter
{
    /** Rows per round-trip. Sized to stay well inside MySQL's placeholder limit. */
    private const CHUNK = 500;

    /** DECIMAL(18,6) on both sides — this catches scale drift, not float noise. */
    private const EPSILON = 0.0000005;

    /**
     * How long after a bar CLOSES it may still be restated. Approved 2026-08-05 for m1; the rule is
     * granularity-aware rather than m1-specific, so a coarser timeframe inherits it from its own bar
     * length without a second constant to keep in sync.
     */
    private const FINALIZATION_GRACE_MINUTES = 3;

    /**
     * Idempotent. Re-running with identical bars updates in place and inserts nothing.
     *
     * @param  Bar[]  $bars
     */
    public function write(
        Instrument $instrument,
        Granularity $granularity,
        string $provider,
        BarGrade $grade,
        array $bars,
        int $revision = 0,
    ): BarWriteResult {
        if ($bars === []) {
            return BarWriteResult::zero();
        }

        $result = BarWriteResult::zero();

        foreach (array_chunk($bars, self::CHUNK) as $chunk) {
            $result = $result->merge(
                $this->writeChunk($instrument, $granularity, $provider, $grade, $chunk, $revision)
            );
        }

        return $result;
    }

    /** @param Bar[] $chunk */
    private function writeChunk(
        Instrument $instrument,
        Granularity $granularity,
        string $provider,
        BarGrade $grade,
        array $chunk,
        int $revision,
    ): BarWriteResult {
        $now = now();
        $conflicts = [];

        // Collapse duplicates WITHIN the batch first. Two identical bars for one instant are one
        // fact; two differing bars are a conflict that must not reach the table at all.
        $incoming = [];
        foreach ($chunk as $bar) {
            $ts = $bar->ts->utc()->format('Y-m-d H:i:s');
            if (isset($incoming[$ts])) {
                $found = $this->compare($instrument->id, $granularity->value, $ts, $incoming[$ts], $bar);
                if ($found !== []) {
                    $conflicts = array_merge($conflicts, $found);
                    unset($incoming[$ts]);
                }

                continue;
            }
            $incoming[$ts] = $bar;
        }

        $existing = DB::table('instrument_bars')
            ->where('instrument_id', $instrument->id)
            ->where('granularity', $granularity->value)
            ->whereIn('ts_utc', array_keys($incoming))
            ->get(['ts_utc', 'open', 'high', 'low', 'close', 'volume', 'open_interest', 'revision'])
            ->keyBy(fn ($r) => CarbonImmutable::parse((string) $r->ts_utc)->format('Y-m-d H:i:s'));

        $rows = [];
        $updated = 0;
        $restated = 0;
        foreach ($incoming as $ts => $bar) {
            $stored = $existing->get($ts);
            $rowRevision = $revision;

            if ($stored !== null) {
                $found = $this->compareStored($instrument->id, $granularity->value, $ts, $stored, $bar);
                if ($found !== []) {
                    if ($this->isFinalized($granularity, $ts)) {
                        $conflicts = array_merge($conflicts, $found);

                        continue; // a finalized bar is immutable
                    }

                    // Still forming: correct it, and say so in `revision`. The caller's revision is
                    // deliberately overridden — the store owns the count of times a bar was restated.
                    $rowRevision = (int) $stored->revision + 1;
                    $restated++;
                } else {
                    $updated++;
                }
            }

            // ts_utc is DATETIME: it must be handed over as a UTC wall-clock string, never as a
            // driver-converted instant, or the connection timezone reintroduces the +5:30 skew
            // this table exists to make structurally impossible.
            $rows[] = [
                'instrument_id' => $instrument->id,
                'granularity' => $granularity->value,
                'ts_utc' => $ts,
                'open' => $bar->open, 'high' => $bar->high, 'low' => $bar->low, 'close' => $bar->close,
                'volume' => $bar->volume, 'open_interest' => $bar->oi,
                // provider + grade keep their own semantics across a restatement: a corrected bar is
                // still an observation from the same provider, not a different kind of evidence.
                'provider' => $provider, 'grade' => $grade->value, 'revision' => $rowRevision,
                'created_at' => $now, 'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::table('instrument_bars')->upsert(
                $rows,
                ['instrument_id', 'granularity', 'ts_utc'],
                ['open', 'high', 'low', 'close', 'volume', 'open_interest', 'provider', 'grade', 'revision', 'updated_at'],
            );
        }

        $skipped = count($chunk) - count($rows);

        return new BarWriteResult(
            new SyncCounts(
                fetched: count($chunk),
                inserted: count($rows) - $updated - $restated,
                updated: $updated + $restated,
            ),
            $conflicts,
            $skipped,
            $restated,
        );
    }

    /**
     * The one APPROVED precedence rule (doc 18 D1; owner 4 Dec 2026): a finalized minute that came from a live
     * fallback broker (`$from`) is replaced by the primary broker's settled copy of the same minute (`$to`). Only rows
     * whose stored provider is `$from` are touched; a minute from the primary or any other broker never is. A changed
     * value raises `revision` (recorded, never silent); the fallback's own copy stays in instrument_bars_raw.
     *
     * @param  Bar[]  $bars  the primary's settled bars
     * @return array{promoted: int, restated: int}
     */
    public function promote(Instrument $instrument, Granularity $granularity, string $from, string $to, array $bars): array
    {
        $promoted = 0;
        $restated = 0;
        foreach (array_chunk($bars, self::CHUNK) as $chunk) {
            $byTs = [];
            foreach ($chunk as $bar) {
                $byTs[$bar->ts->utc()->format('Y-m-d H:i:s')] = $bar;
            }
            $stored = DB::table('instrument_bars')->where('instrument_id', $instrument->id)
                ->where('granularity', $granularity->value)->where('provider', $from)->whereIn('ts_utc', array_keys($byTs))
                ->get(['ts_utc', 'open', 'high', 'low', 'close', 'volume', 'open_interest', 'revision']);
            foreach ($stored as $row) {
                $ts = CarbonImmutable::parse((string) $row->ts_utc)->format('Y-m-d H:i:s');
                $bar = $byTs[$ts];
                $oi = $bar->oi ?? ($row->open_interest === null ? null : (float) $row->open_interest);
                $bar = new Bar($bar->ts, $bar->open, $bar->high, $bar->low, $bar->close, $bar->volume, $oi);
                $changed = $this->compareStored($instrument->id, $granularity->value, $ts, $row, $bar) !== [];
                DB::table('instrument_bars')->where('instrument_id', $instrument->id)->where('granularity', $granularity->value)
                    ->where('ts_utc', $ts)->where('provider', $from)
                    ->update(['open' => $bar->open, 'high' => $bar->high, 'low' => $bar->low, 'close' => $bar->close,
                        'volume' => $bar->volume, 'open_interest' => $bar->oi, 'provider' => $to,
                        'revision' => (int) $row->revision + ($changed ? 1 : 0), 'updated_at' => now()]);
                $promoted++;
                $restated += $changed ? 1 : 0;
            }
        }

        return ['promoted' => $promoted, 'restated' => $restated];
    }

    /**
     * A bar is final once its own duration plus the grace window has elapsed.
     *
     * Granularities with no fixed bar length (per_capture, tick, d1) are treated as final on
     * arrival: without a known close instant there is no principled window, and inventing one
     * would be exactly the over-engineering this rule was scoped to avoid. They therefore keep
     * the strict conflict behaviour.
     */
    private function isFinalized(Granularity $granularity, string $tsUtc): bool
    {
        $minutes = $granularity->barLengthMinutes();
        if ($minutes === null) {
            return true;
        }

        return CarbonImmutable::now('UTC')->greaterThan(
            CarbonImmutable::parse($tsUtc, 'UTC')->addMinutes($minutes + self::FINALIZATION_GRACE_MINUTES)
        );
    }

    /** @return list<BarConflict> */
    private function compare(int $instrumentId, string $granularity, string $ts, Bar $a, Bar $b): array
    {
        $fields = [
            'open' => [$a->open, $b->open], 'high' => [$a->high, $b->high],
            'low' => [$a->low, $b->low], 'close' => [$a->close, $b->close],
            'volume' => [$a->volume, $b->volume], 'open_interest' => [$a->oi, $b->oi],
        ];

        return $this->diff($instrumentId, $granularity, $ts, $fields);
    }

    /** @return list<BarConflict> */
    private function compareStored(int $instrumentId, string $granularity, string $ts, object $stored, Bar $bar): array
    {
        $fields = [
            'open' => [(float) $stored->open, $bar->open],
            'high' => [(float) $stored->high, $bar->high],
            'low' => [(float) $stored->low, $bar->low],
            'close' => [(float) $stored->close, $bar->close],
            'volume' => [$stored->volume === null ? null : (float) $stored->volume, $bar->volume],
            'open_interest' => [$stored->open_interest === null ? null : (float) $stored->open_interest, $bar->oi],
        ];

        return $this->diff($instrumentId, $granularity, $ts, $fields);
    }

    /**
     * @param  array<string, array{0: ?float, 1: ?float}>  $fields
     * @return list<BarConflict>
     */
    private function diff(int $instrumentId, string $granularity, string $ts, array $fields): array
    {
        $out = [];
        foreach ($fields as $field => [$a, $b]) {
            $differs = ($a === null || $b === null)
                ? $a !== $b
                : abs($a - $b) > self::EPSILON;

            if ($differs) {
                $out[] = new BarConflict($instrumentId, $granularity, $ts, $field, $a, $b);
            }
        }

        return $out;
    }
}
