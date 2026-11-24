<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Sessions\SessionCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Coarse market-hours gate (IST) so the forward archive isn't polluted with stale
 * off-hours captures. Weekday + time-window only — exchange holidays are NOT modelled
 * yet (a holiday would capture the prior session's frozen OI; refine with a calendar
 * later). NSE/BSE cash-index F&O: 09:15–15:30; MCX: 09:00–23:30 while New York is on daylight saving, else 09:00–23:55
 * (SessionCatalog::mcxClose, the one owner of that rule; 23 Nov 2026 MCX traded to 23:55 and capture stopped at 23:30).
 */
final class MarketSession
{
    /** Venue-local times in WINDOWS are IST; every Indian venue this system captures uses it. */
    private const DEFAULT_TIMEZONE = 'Asia/Kolkata';

    /** @var array<string, array{0:string,1:string,2:string}|null> per-instance memo for DB lookups */
    private array $resolved = [];

    private ?array $seenCache = null;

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

    /**
     * The window for a session key, and the timezone it is expressed in.
     *
     * Two sources, in order:
     *
     *   1. WINDOWS — the capture-run keys ('nse', 'nifty', 'mcx', …). These are RUN groupings, not
     *      venues: several map to the same clock so their cycles get separate mutexes. They stay in
     *      code because they encode how capture is split, not what a market's hours are.
     *
     *   2. `exchange_segments` — any other key is looked up as a segment code (NASDAQ_EQ, MCX_FO …)
     *      with its venue's own timezone. This is what lets a new market be onboarded and captured
     *      without editing this class, and it is why the hours are read rather than restated: the
     *      segment row is already the system's answer for when that venue trades.
     *
     * @return array{0: string, 1: string, 2: string}|null  [open, close, timezone]
     */
    private function window(string $session, ?CarbonImmutable $on = null): ?array
    {
        if (isset(self::WINDOWS[$session])) {
            [$open, $close] = self::WINDOWS[$session];
            $on ??= CarbonImmutable::now();
            if ($session === 'mcx') {
                $close = SessionCatalog::mcxClose($on->utc()->toDateTimeImmutable());
            }
            // an exchange holiday (config/market_holidays.php): MCX evening- or morning-only shifts the window
            $holiday = $this->holiday($session, $on);
            if ($holiday === 'evening') {
                $open = (string) config('market_holidays.evening_open', '17:00');
            } elseif ($holiday === 'morning') {
                $close = (string) config('market_holidays.morning_close', '17:00');
            }

            return [$open, $close, self::DEFAULT_TIMEZONE];
        }

        if (array_key_exists($session, $this->resolved)) {
            return $this->resolved[$session];
        }

        $row = DB::table('exchange_segments as es')
            ->leftJoin('exchanges as e', 'e.id', '=', 'es.exchange_id')
            ->whereRaw('UPPER(es.code) = ?', [strtoupper($session)])
            ->where('es.is_active', true)
            ->select(['es.session_open', 'es.session_close', 'e.timezone'])
            ->first();

        // A segment with no declared hours (FX, crypto) is continuous, not closed — treating a
        // missing window as "shut" would silently stop collection for every 24/7 market.
        return $this->resolved[$session] = match (true) {
            $row === null => null,
            $row->session_open === null || $row->session_close === null => ['00:00', '23:59', $row->timezone ?: self::DEFAULT_TIMEZONE],
            default => [
                CarbonImmutable::parse($row->session_open)->format('H:i'),
                CarbonImmutable::parse($row->session_close)->format('H:i'),
                $row->timezone ?: self::DEFAULT_TIMEZONE,
            ],
        };
    }

    /** The venue a capture-run key trades on, for the holiday list: nse (NSE + BSE) or mcx; null for others. */
    private function venueOf(string $session): ?string
    {
        return match (true) {
            $session === 'mcx' => 'mcx',
            in_array($session, ['nse', 'nifty', 'sensex', 'nse_sa', 'nse_stk', 'nse_stk2'], true) => 'nse',
            default => null,
        };
    }

    /**
     * 'closed' · 'evening' · 'morning' on an exchange holiday for this run's venue (IST date), else null. What the
     * exchange was SEEN doing that day wins (the calendar row the keeper wrote from Fyers' market status,
     * market:calendar-keep); else the published list (config/market_holidays.php).
     */
    public function holiday(string $session, ?CarbonImmutable $on = null): ?string
    {
        $venue = $this->venueOf($session);
        if ($venue === null) {
            return null;
        }
        $day = ($on ?? CarbonImmutable::now())->setTimezone(self::DEFAULT_TIMEZONE)->toDateString();
        $seen = $this->seen()[$venue][$day] ?? null;
        if ($seen !== null) {
            return $seen === 'trading' ? null : $seen;
        }

        return config("market_holidays.days.{$day}.{$venue}");
    }

    /** venue => date => closed|evening|trading, from the calendar rows written live from Fyers (kept 60 s). */
    private function seen(): array
    {
        if ($this->seenCache !== null) {
            return $this->seenCache;
        }
        try {
            return $this->seenCache = \Illuminate\Support\Facades\Cache::remember('market-session:calendar', 60, function () {
                $out = [];
                $rows = DB::table('trading_calendar as c')->join('exchange_segments as s', 's.id', '=', 'c.exchange_segment_id')
                    ->whereIn('s.code', ['NSE_IDX', 'MCX_FUT'])->where('c.source', 'fyers-market-status')
                    ->where('c.date', '>=', now('Asia/Kolkata')->subDays(7)->toDateString())
                    ->get(['s.code', 'c.date', 'c.is_trading_day', 'c.session_open']);
                foreach ($rows as $r) {
                    $venue = $r->code === 'MCX_FUT' ? 'mcx' : 'nse';
                    $out[$venue][substr((string) $r->date, 0, 10)] = ! $r->is_trading_day ? 'closed'
                        : (substr((string) $r->session_open, 0, 5) === config('market_holidays.evening_open', '17:00') ? 'evening' : 'trading');
                }

                return $out;
            });
        } catch (\Throwable) {
            return $this->seenCache = [];   // no database (a unit test, an outage): the published list alone
        }
    }

    /** The holiday's name for a run's venue today (for messages), else null. */
    public function holidayName(string $session, ?CarbonImmutable $on = null): ?string
    {
        $day = ($on ?? CarbonImmutable::now())->setTimezone(self::DEFAULT_TIMEZONE)->toDateString();

        return $this->holiday($session, $on) === null ? null : config("market_holidays.days.{$day}.name");
    }

    /** The capture-run key whose clock matches a segment code, for consumers holding a segment. */
    public function sessionKeyForSegment(string $segmentCode): ?string
    {
        return match (strtoupper($segmentCode)) {
            'NSE_FO', 'NSE_IDX', 'NSE_CM', 'BSE_FO', 'BSE_IDX' => 'nse',
            'MCX_FO', 'MCX_FUT' => 'mcx',
            'CDS' => 'cds',
            // Not one of the Indian capture groupings — the segment code IS the key, resolved
            // from exchange_segments by window().
            default => $this->window($segmentCode) === null ? null : $segmentCode,
        };
    }

    /**
     * A session's hours as data, for a monitor outside PHP (the Feed Guard, docs/api-work/17): it must use exactly these
     * windows, never its own copy. Null for an unknown key.
     *
     * @return array{open: string, close: string, timezone: string}|null
     */
    public function hours(string $session, ?CarbonImmutable $on = null): ?array
    {
        $w = $this->window($session, $on);
        $holiday = $this->holiday($session, $on);

        return $w === null ? null : ['open' => $w[0], 'close' => $w[1], 'timezone' => $w[2],
            'closed' => $holiday === 'closed', 'holiday' => $this->holidayName($session, $on)];
    }

    public function isOpen(string $session, ?CarbonImmutable $now = null): bool
    {
        $window = $this->window($session, $now);
        if ($window === null) {
            return false;
        }

        [$open, $close, $timezone] = $window;

        $now = ($now ?? CarbonImmutable::now())->setTimezone($timezone);
        if ($now->isWeekend() || $this->holiday($session, $now) === 'closed') {
            return false;
        }

        return $now->format('H:i') >= $open && $now->format('H:i') <= $close;
    }

    /** Length of a session's trading window in minutes (null for an unknown session key). */
    public function sessionMinutes(string $session, ?CarbonImmutable $on = null): ?int
    {
        $window = $this->window($session, $on);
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
        $window = $this->window($session, $on);
        if ($window === null) {
            return null;
        }

        [$h, $m] = array_map('intval', explode(':', $window[1]));

        return $on->setTimezone($window[2])->setTime($h, $m, 0);
    }

    /**
     * Minutes elapsed since this session opened today, or null if the market is closed /
     * weekend / unknown key. Lets a monitor wait until a session has been open long enough
     * before judging capture staleness, so it doesn't false-alarm right at the bell.
     */
    public function minutesSinceOpen(string $session, ?CarbonImmutable $now = null): ?int
    {
        $window = $this->window($session, $now);
        if ($window === null) {
            return null;
        }

        $now = ($now ?? CarbonImmutable::now())->setTimezone($window[2]);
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
        $window = $this->window($session, $now);
        if ($window === null) {
            return null;
        }

        $now = ($now ?? CarbonImmutable::now())->setTimezone($window[2]);
        if ($now->isWeekend() || $this->holiday($session, $now) === 'closed') {
            return null;
        }

        [$open, $close] = $window;
        $hm = $now->format('H:i');

        if ($hm < $open) {
            return 0;
        }
        if ($hm > $close) {
            return $this->sessionMinutes($session, $now) ?? 0;
        }

        return $this->minutesSinceOpen($session, $now) ?? 0;
    }
}
