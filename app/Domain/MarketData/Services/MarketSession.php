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
}
