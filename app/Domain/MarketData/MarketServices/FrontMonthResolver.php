<?php

namespace App\Domain\MarketData\MarketServices;

use App\Domain\MarketData\Identity\Models\Instrument;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * MARKET SERVICES — the first member of the layer (final sign-off F1).
 *
 * Front / next / far month are ROLES, not instruments. `NIFTY 28JUL26 FUT` is the instrument —
 * dated and immutable. "Front month" is a time-varying label that points at it and moves to AUG the
 * moment JUL expires. Storing the role as identity is what produces a price series that silently
 * jumps at every roll, quietly corrupting any backtest that spans one; so the role is resolved, never
 * persisted (domain model §3.7).
 *
 * It lives here rather than in a consumer because market rules that several engines need must be
 * shared or they drift. Market Structure, Strategy Lab, Option Structure and Morning Brief all need
 * "the front month", and four independent implementations will disagree during expiry week — exactly
 * when it matters most. This platform has already paid that bill once: three chain-capture providers
 * each resolved spot independently, one had wrong symbology, and NIFTY carried a null spot for a
 * whole session.
 *
 * TWO INVARIANTS:
 *
 *   MS-1 · Pure. No provider calls, no user state, no writes. Deterministic for a given
 *          (instrument set, as-of). It does read instruments — "pure" here means clock-free,
 *          provider-free and side-effect-free, not literally I/O-free.
 *
 *   MS-2 · Explicit as-of. NEVER reads the clock.
 *
 * MS-2 is the load-bearing one. NIFTY's front month is JUL on 2026-07-27 and AUG on 2026-07-29. A
 * resolver that calls now() internally is correct in production and silently wrong in every Replay,
 * every backtest and every historical analysis — and because it still returns a *plausible* contract,
 * the defect never surfaces as an error. It surfaces as strategies that backtest well and fail live.
 * There is no caller-side workaround for a service that reads the clock, which is why the parameter
 * is required rather than defaulted.
 */
final class FrontMonthResolver
{
    /** The nearest live contract at $asOf. */
    public function frontMonth(int $productId, CarbonImmutable $asOf): ?Instrument
    {
        return $this->nth($productId, 0, $asOf);
    }

    public function nextMonth(int $productId, CarbonImmutable $asOf): ?Instrument
    {
        return $this->nth($productId, 1, $asOf);
    }

    public function farMonth(int $productId, CarbonImmutable $asOf): ?Instrument
    {
        return $this->nth($productId, 2, $asOf);
    }

    /** The $n-th live contract by expiry, 0-indexed. Null when the ladder is shorter than $n. */
    public function nth(int $productId, int $n, CarbonImmutable $asOf): ?Instrument
    {
        return $this->ladder($productId, $asOf)->values()->get($n);
    }

    /**
     * The full live ladder at $asOf, nearest expiry first — the single query the individual
     * accessors share, so resolving all three roles costs one pass rather than three.
     *
     * @return Collection<int, Instrument>
     */
    public function ladder(int $productId, CarbonImmutable $asOf): Collection
    {
        $asOfUtc = $asOf->utc();

        return Instrument::query()
            ->with('product.schedule.exchange')
            ->where('product_id', $productId)
            ->where('is_active', true)
            ->whereNotNull('expiry_date')
            // Cheap date-level prefilter; the exact session-close boundary is applied below.
            ->whereDate('expiry_date', '>=', $asOfUtc->subDay()->toDateString())
            ->orderBy('expiry_date')
            ->get()
            ->filter(fn (Instrument $i) => $this->expiresAt($i)->gte($asOfUtc))
            ->values();
    }

    /**
     * The role an instrument holds at $asOf — the reverse lookup, for stamping an execution or a
     * derived fact with the role that was true when it happened rather than the role it holds now.
     */
    public function roleOf(Instrument $instrument, CarbonImmutable $asOf): ?string
    {
        if ($instrument->product_id === null) {
            return null;
        }

        $index = $this->ladder($instrument->product_id, $asOf)
            ->search(fn (Instrument $i) => $i->id === $instrument->id);

        return match ($index) {
            0 => 'front',
            1 => 'next',
            2 => 'far',
            false, null => null,
            default => 'deferred',
        };
    }

    /**
     * The instant a contract stops existing: its expiry DATE at the venue's session close, in UTC.
     *
     * Date-level comparison is not sufficient. A contract expiring today is still the front month
     * during the session and is gone after the close — so replaying 2026-07-28 at 16:00 IST must
     * yield AUG, while 2026-07-28 at 11:00 IST yields JUL. Treating expiry as end-of-day would make
     * the roll happen at midnight, several hours after the market actually rolled.
     *
     * Falls back to end-of-day when a product has no schedule, which is conservative: it keeps the
     * contract alive slightly too long rather than retiring it early.
     */
    private function expiresAt(Instrument $instrument): CarbonImmutable
    {
        $schedule = $instrument->product?->schedule;
        $timezone = $schedule?->exchange?->timezone ?? 'Asia/Kolkata';
        $close = $schedule?->session_close;

        $expiry = CarbonImmutable::parse($instrument->expiry_date)->toDateString();

        if ($close === null) {
            return CarbonImmutable::parse($expiry.' 23:59:59', $timezone)->utc();
        }

        return CarbonImmutable::parse($expiry.' '.CarbonImmutable::parse($close)->format('H:i:s'), $timezone)->utc();
    }
}
