<?php

namespace App\Domain\MarketData\Services;

use Carbon\CarbonImmutable;

/**
 * Coarse market-hours gate (IST) so the forward archive isn't polluted with stale
 * off-hours captures. Weekday + time-window only — exchange holidays are NOT modelled
 * yet (a holiday would capture the prior session's frozen OI; refine with a calendar
 * later). NSE/BSE cash-index F&O: 09:15–15:30; MCX: 09:00–23:30.
 */
final class MarketSession
{
    private const WINDOWS = [
        'nse' => ['09:15', '15:30'],
        // Monday dual-provider split: NIFTY and SENSEX each get their own concurrent run (full-depth
        // 4-expiry), and the SmartAPI-served secondary indices (MIDCPNIFTY/FINNIFTY) get theirs. All
        // share the NSE cash-index F&O window; separate keys = separate mutexes = concurrent capture.
        'nifty' => ['09:15', '15:30'],
        'sensex' => ['09:15', '15:30'],
        'nse_sa' => ['09:15', '15:30'],
        // Same clock as 'nse' — a SEPARATE key only so single-stock F&O captures as its own
        // scheduled run. The capture cycle is serial, so the key is the unit of concurrency:
        // ~200 legs per stock would otherwise push the index cycle (~39s of a 60s cadence)
        // past the bell, and withoutOverlapping then drops every other minute. Distinct
        // command string = distinct mutex = runs alongside 'nse' instead of extending it.
        'nse_stk' => ['09:15', '15:30'],
        // Second single-stock run (HDFCBANK/ICICIBANK/ADANIENT) — same NSE hours, separate mutex so
        // it captures concurrently with nse/nse_stk rather than extending either serial cycle.
        'nse_stk2' => ['09:15', '15:30'],
        'mcx' => ['09:00', '23:30'],
        'cds' => ['09:00', '17:00'], // currency derivatives
    ];

    public function isOpen(string $session, ?CarbonImmutable $now = null): bool
    {
        $window = self::WINDOWS[$session] ?? null;
        if ($window === null) {
            return false;
        }

        $now = ($now ?? CarbonImmutable::now())->setTimezone('Asia/Kolkata');
        if ($now->isWeekend()) {
            return false;
        }

        [$open, $close] = $window;

        return $now->format('H:i') >= $open && $now->format('H:i') <= $close;
    }

    /** Length of a session's trading window in minutes (null for an unknown session key). */
    public function sessionMinutes(string $session): ?int
    {
        $window = self::WINDOWS[$session] ?? null;
        if ($window === null) {
            return null;
        }

        [$open, $close] = $window;

        return (int) CarbonImmutable::createFromFormat('H:i', $open)
            ->diffInMinutes(CarbonImmutable::createFromFormat('H:i', $close));
    }

    /**
     * The bell for this session on a given day, in IST. Null for an unknown session key.
     * Time-parameterised on purpose — the Evidence platform needs the close of a PAST session as
     * readily as today's, and must never consult a clock to get it.
     */
    public function closeAt(string $session, CarbonImmutable $on): ?CarbonImmutable
    {
        $window = self::WINDOWS[$session] ?? null;
        if ($window === null) {
            return null;
        }

        [$h, $m] = array_map('intval', explode(':', $window[1]));

        return $on->setTimezone('Asia/Kolkata')->setTime($h, $m, 0);
    }

    /**
     * Minutes elapsed since this session opened today, or null if the market is closed /
     * weekend / unknown key. Lets a monitor wait until a session has been open long enough
     * before judging capture staleness, so it doesn't false-alarm right at the bell.
     */
    public function minutesSinceOpen(string $session, ?CarbonImmutable $now = null): ?int
    {
        $window = self::WINDOWS[$session] ?? null;
        if ($window === null) {
            return null;
        }

        $now = ($now ?? CarbonImmutable::now())->setTimezone('Asia/Kolkata');
        if (! $this->isOpen($session, $now)) {
            return null;
        }

        [$h, $m] = array_map('intval', explode(':', $window[0]));

        return (int) $now->setTime($h, $m)->diffInMinutes($now);
    }

    /**
     * Minutes of TODAY's session that have elapsed as of $now: 0 before the open,
     * rising to the full window while open, and the full window once the session
     * has closed for the day. Null on weekends / unknown session key (nothing was
     * expected). Lets a monitor compare actual bar counts against how much of the
     * session has genuinely run, so a market that simply hasn't opened yet never
     * reads as a gap.
     */
    public function expectedElapsedMinutes(string $session, ?CarbonImmutable $now = null): ?int
    {
        $window = self::WINDOWS[$session] ?? null;
        if ($window === null) {
            return null;
        }

        $now = ($now ?? CarbonImmutable::now())->setTimezone('Asia/Kolkata');
        if ($now->isWeekend()) {
            return null;
        }

        [$open, $close] = $window;
        $hm = $now->format('H:i');

        if ($hm < $open) {
            return 0;
        }
        if ($hm > $close) {
            return $this->sessionMinutes($session) ?? 0;
        }

        return $this->minutesSinceOpen($session, $now) ?? 0;
    }
}
