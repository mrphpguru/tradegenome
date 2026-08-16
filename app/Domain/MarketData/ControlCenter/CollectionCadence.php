<?php

namespace App\Domain\MarketData\ControlCenter;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Whether a collection policy is due, and the record that it ran.
 *
 * The scheduler wakes on a fixed tick; a policy declares how often it actually wants collecting.
 * Those are different questions, and until now only the first was being asked — so a policy asking
 * for every five minutes was swept on every tick regardless, and `cadence_seconds` was decoration.
 *
 * Not a scheduler. It answers one question about one row and records one timestamp; the scheduler
 * still decides when anything wakes up. No queue, no allocator, no priority, no per-provider rule —
 * a policy is due or it is not, and that is derived from its own declared cadence.
 *
 * Fact-agnostic by construction: it reads `cadence_seconds` and nothing else about the policy, so
 * bars, quotes and any later fact type gate identically without this class learning about them.
 */
final class CollectionCadence
{
    /**
     * How early a tick may fire and still count as due.
     *
     * Without it, a cadence equal to the scheduler's own interval silently HALVES collection: a
     * sweep stamped at 10:00:00.4 followed by a tick at 10:00:59.9 is 59.5s of elapsed time against
     * a 60s cadence, so it is skipped and the series is really collected every two minutes. That
     * failure is invisible — every run looks successful, there are simply fewer of them — and this
     * codebase has already lost non-backfillable intraday data to exactly that class of bug.
     *
     * Cadence is a floor on request rate, not a precise period, so spending a few seconds of slack
     * to stay robust against tick jitter costs nothing that matters.
     */
    private const TICK_TOLERANCE_SECONDS = 5;

    /**
     * A policy with no cadence declared has nothing to enforce, so it runs whenever it is swept —
     * absence of a rule is not a reason to withhold collection.
     */
    public function isDue(object $policy, ?CarbonImmutable $asOf = null): bool
    {
        $cadence = (int) ($policy->cadence_seconds ?? 0);
        if ($cadence <= 0) {
            return true;
        }

        $last = $policy->last_attempted_at ?? null;
        if ($last === null) {
            return true;   // never swept — a new policy should not wait out a cadence it has no history for
        }

        $asOf ??= CarbonImmutable::now('UTC');
        $elapsed = CarbonImmutable::parse($last, 'UTC')->diffInSeconds($asOf, absolute: false);

        // A clock that moved backwards (NTP correction, a replayed --as-of) would otherwise park the
        // policy until real time caught up. Treat any non-forward interval as due.
        if ($elapsed < 0) {
            return true;
        }

        return $elapsed >= $cadence - self::TICK_TOLERANCE_SECONDS;
    }

    /**
     * Stamped when the sweep BEGINS, not when it ends.
     *
     * Stamping on completion would make the effective interval cadence PLUS however long the sweep
     * took, so a slow run would quietly stretch its own cadence — and the slower it got, the less
     * often it would run.
     */
    public function stamp(object $policy, ?CarbonImmutable $asOf = null): void
    {
        DB::table('collection_policies')
            ->where('id', $policy->id)
            ->update(['last_attempted_at' => ($asOf ?? CarbonImmutable::now('UTC'))->toDateTimeString()]);
    }
}
