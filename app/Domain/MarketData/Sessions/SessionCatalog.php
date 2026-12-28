<?php

declare(strict_types=1);

namespace App\Domain\MarketData\Sessions;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * The one session catalog (config/sessions.json, doc 75) for TradeGenome. Sentinel's Python
 * (bots/tradegenome_sentinel/session_catalog.py) and viewer JavaScript (sessions.js) read the same file,
 * and a cross-language test keeps sessionOf() identical in all three.
 *
 * Market hours here are DEFAULTS only: the database trading calendar stays the authority for each date.
 * Plain PHP with no framework dependency, so the cross-language test can run it directly.
 */
final class SessionCatalog
{
    private static ?array $catalog = null;

    public static function catalog(): array
    {
        if (self::$catalog === null) {
            $path = dirname(__DIR__, 4).'/config/sessions.json';
            self::$catalog = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        }

        return self::$catalog;
    }

    /** Default open / close (HH:MM, local) and time zone of a venue: nse, mcx, cme. */
    public static function marketHours(string $venue): array
    {
        $m = self::catalog()['markets'][strtolower($venue)] ?? self::catalog()['markets']['nse'];

        return ['open' => $m['open'] ?? null, 'close' => $m['close'] ?? null, 'tz' => $m['tz']];
    }

    /**
     * Curated special sessions of a venue (doc 103 N3): date (Y-m-d) => [name, open, close (HH:MM, local), breaks?].
     * The only trading outside the venue's normal days / hours; empty when the catalog lists none.
     *
     * @return array<string, array{name: string, open: string, close: string, breaks?: array<int, array{0: string, 1: string}>}>
     */
    public static function specialSessions(string $venue = 'nse'): array
    {
        return (array) (self::catalog()['markets'][strtolower($venue)]['special_sessions'] ?? []);
    }

    /** Default open as HH:MM:SS, the shape the trading calendar stores. */
    public static function defaultOpen(string $venue = 'nse'): string
    {
        return self::marketHours($venue)['open'].':00';
    }

    public static function defaultClose(string $venue = 'nse'): string
    {
        return self::marketHours($venue)['close'].':00';
    }

    /** The session set a market's tables use: world, nse or mcx (catalog market_sets; anything else = world). */
    public static function setOf(?string $market): string
    {
        return self::catalog()['market_sets'][strtolower((string) $market)] ?? 'world';
    }

    /**
     * The clock times an Indian market can trade between, for a time typed by hand: NSE 09:15–15:30, MCX 09:00–23:55 (its later,
     * winter close). Null for a market that trades round the clock (CoinDCX).
     *
     * @return array{open: string, close: string, tz: string}|null
     */
    public static function clockHours(?string $market): ?array
    {
        $set = self::setOf($market);

        return match ($set) {
            'nse' => self::marketHours('nse'),
            'mcx' => ['close' => self::catalog()['indian']['mcx']['close']['us_standard']] + self::marketHours('mcx'),
            default => null,
        };
    }

    /** MCX non-agri close (HH:MM IST) on the instant's date: 23:30 while New York is on daylight saving, else 23:55. */
    public static function mcxClose(DateTimeImmutable $utc): string
    {
        $c = self::catalog()['indian']['mcx']['close'];

        return $utc->setTimezone(new DateTimeZone($c['follows']))->format('I') === '1' ? $c['us_dst'] : $c['us_standard'];
    }

    /**
     * THE analysis session of an instant (epoch milliseconds or a date) for a market's session set:
     * world → ldn_ny, london, newyork, asia or off; nse → nse_pre, nse_open, nse_mid, nse_close or closed;
     * mcx → mcx_day, mcx_europe, mcx_us or closed. No market = world.
     */
    public static function sessionOf(DateTimeInterface|int $t, ?string $market = null): string
    {
        $utc = $t instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($t)->setTimezone(new DateTimeZone('UTC'))
            : (new DateTimeImmutable('@'.intdiv($t, 1000)))->setTimezone(new DateTimeZone('UTC'));
        $kind = self::setOf($market);
        if ($kind !== 'world') {
            return self::indianOf($kind, $utc);
        }
        $world = self::catalog()['world'];
        $on = [];
        foreach ($world['windows'] as $w) {
            if ($w['kind'] === 'session' && self::active($w, $utc)) {
                $on[] = $w['id'];
            }
        }
        if (count(array_intersect($world['overlap']['of'], $on)) === count($world['overlap']['of'])) {
            $on[] = $world['overlap']['id'];
        }
        foreach ($world['partition']['order'] as $id) {
            if (in_array($id, $on, true)) {
                return $id;
            }
        }

        return $world['partition']['rest']['id'];
    }

    private static function indianOf(string $kind, DateTimeImmutable $utc): string
    {
        $cfg = self::catalog()['indian'][$kind];
        $local = $utc->setTimezone(new DateTimeZone($cfg['tz']));
        $mins = static function (string $hm): int {
            [$h, $m] = array_map('intval', explode(':', $hm));

            return $h * 60 + $m;
        };
        if (in_array((int) $local->format('N'), $cfg['days'], true)) {
            $m = (int) $local->format('G') * 60 + (int) $local->format('i');
            foreach ($cfg['buckets'] as $b) {
                $end = $b['end'] === 'close' ? self::mcxClose($utc) : $b['end'];
                if ($mins($b['start']) <= $m && $m < $mins($end)) {
                    return $b['id'];
                }
            }
        }

        return $cfg['rest']['id'];
    }

    private static function active(array $w, DateTimeImmutable $utc): bool
    {
        $tz = new DateTimeZone($w['tz']);
        $local = $utc->setTimezone($tz);
        foreach ([0, 1] as $back) {
            $day = $local->setTime(0, 0)->modify("-{$back} day");
            if (! in_array((int) $day->format('N'), $w['days'], true)) {
                continue;
            }
            [$sh, $sm] = array_map('intval', explode(':', $w['start']));
            [$eh, $em] = array_map('intval', explode(':', $w['end']));
            $a = $day->setTime($sh, $sm);
            $b = ($eh * 60 + $em > $sh * 60 + $sm) ? $day->setTime($eh, $em) : $day->modify('+1 day')->setTime($eh, $em);
            if ($a <= $local && $local < $b) {
                return true;
            }
        }

        return false;
    }

    // ---- named windows (SB-3 §4h; THUMB RULE owner 17 Dec 2026: every session or window comes from this catalog) ------

    /** A named window with its world window filled in: id, name, sets, from?, to?, minutes?, world?. */
    public static function namedWindow(string $id): ?array
    {
        foreach (self::catalog()['named']['windows'] as $w) {
            if ($w['id'] === $id) {
                if (isset($w['world'])) {
                    foreach (self::catalog()['world']['windows'] as $ww) {
                        if ($ww['id'] === $w['world']) {
                            return $w + ['name' => $ww['name'], 'tz' => $ww['tz'], 'start' => $ww['start'], 'end' => $ww['end'], 'days' => $ww['days']];
                        }
                    }
                }

                return $w;
            }
        }

        return null;
    }

    /** @return list<array> the named windows a market can use (its session set), in catalog order; null = all */
    public static function namedWindows(?string $market = null): array
    {
        $kind = self::setOf($market);
        $out = [];
        foreach (self::catalog()['named']['windows'] as $w) {
            if ($market === null || in_array($kind, $w['sets'], true)) {
                $out[] = self::namedWindow($w['id']);
            }
        }

        return $out;
    }

    /**
     * The sessions a trade can start by (owner 25 Dec 2026: "are you using our global session"): every named window of the market's
     * set, by itself, under its catalog name. ib = its initial balance's id (null for a part of the day), first = it is longer than
     * its first hour, shut = the market closes when it ends. Clock times are the session's own city's, so they never move; a
     * window that ends in another city has its own close_tz.
     *
     * @return list<array{id: string, name: string, ib: string|null, tz: string, minutes: int, open: string, ib_end: string, close: string, close_tz: string, first: bool, shut: bool}>
     */
    public static function sessionStarts(?string $market = null): array
    {
        $anchors = self::catalog()['named']['anchors'];
        $all = self::namedWindows($market);
        $out = [];
        foreach ($all as $w) {
            if (isset($w['minutes'])) {
                continue;  // an initial balance belongs to the session it opens
            }
            [$from, $to] = isset($w['world'])
                ? [['at' => $w['start'], 'tz' => $w['tz']], ['at' => $w['end'], 'tz' => $w['tz']]]
                : [$anchors[$w['from']], $anchors[$w['to']]];
            $dayEnd = $anchors[self::namedWindow(self::dayWindow($w['sets'][0]))['to']];
            $r = self::resolve($w['id'], self::nextDayWith($w['id'], $from['tz']), $from['tz']);
            $ib = null;
            foreach ($all as $x) {
                $ib ??= ($x['of'] ?? null) === $w['id'] ? $x : null;
            }
            $minutes = (int) ($ib['minutes'] ?? 60);
            $out[] = ['id' => $w['id'], 'name' => $w['name'], 'ib' => $ib['id'] ?? null, 'tz' => $from['tz'], 'minutes' => $minutes, 'open' => $from['at'],
                'ib_end' => (new DateTimeImmutable('2026-01-15 '.$from['at'], new DateTimeZone('UTC')))->modify("+{$minutes} minutes")->format('H:i'),
                'close' => $to['at'] === 'mcx_close' ? self::mcxClose(new DateTimeImmutable) : $to['at'], 'close_tz' => $to['tz'],
                'first' => $r !== null && $r[1] - $r[0] > $minutes * 60000, 'shut' => $to['at'] === $dayEnd['at'] && $to['tz'] === $dayEnd['tz']];
        }

        return $out;
    }

    /** The window that is a session set's trading day (config/levels.json day_window, the engine's own choice). */
    private static function dayWindow(string $set): string
    {
        static $days = null;
        $days ??= json_decode((string) file_get_contents(dirname(__DIR__, 4).'/config/levels.json'), true, 512, JSON_THROW_ON_ERROR)['kinds']['prev_day']['day_window'];

        return $days[$set] ?? $days['world'];
    }

    /**
     * What a session offers as its start: 'open', 'after' (its first hour is over), 'break' (a close past its initial balance's high
     * or low), 'over' (it ended) and 'range' (it ended, then a close past its own high or low until the trading day ends).
     *
     * @return list<string>
     */
    public static function sessionWhens(array $session): array
    {
        return array_keys(array_filter(['open' => true, 'after' => $session['first'], 'break' => $session['ib'] !== null,
            'over' => ! $session['shut'], 'range' => ! $session['shut']]));
    }

    /**
     * What a one-step rule's start says as a session start: which session, and one of sessionWhens(). Null when it is another kind
     * of start.
     *
     * @return array{session: array<string, mixed>, when: string}|null
     */
    public static function sessionStart(array $step): ?array
    {
        $w = $step['window'] ?? [];
        $s = null;
        foreach (isset($w['session']) ? self::sessionStarts() : [] as $x) {
            $s ??= $x['id'] === $w['session'] ? $x : null;
        }
        if ($s === null) {
            return null;
        }
        $p = $step['params'] ?? [];
        $ended = ($w['part'] ?? null) === 'after';
        $break = ($step['block'] ?? null) === 'level' && ($p['what'] ?? 'break') === 'break';
        $when = match (true) {
            ($step['block'] ?? null) === 'at_time' => ($ended ? [0 => 'over'] : [0 => 'open', $s['minutes'] => 'after'])[(int) ($p['after_min'] ?? 0)] ?? null,
            $break && $ended && ($p['items'] ?? []) === ['session:'.$s['id']] => 'range',
            $break && ! $ended && $s['ib'] !== null && ($p['items'] ?? []) === ['session:'.$s['ib']] => 'break',
            default => null,
        };

        return $when === null ? null : ['session' => $s, 'when' => $when];
    }

    /** A session's name inside a sentence: "the London session", "the London Kill Zone", "the NSE trading day". */
    public static function spoken(string $name): string
    {
        return 'the '.$name.(preg_match('/session|zone|range|day|overlap/i', $name) === 1 ? '' : ' session');
    }

    /** "Tokyo", "New York" or "IST" for a time zone. */
    public static function city(string $tz): string
    {
        return $tz === 'Asia/Kolkata' ? 'IST' : str_replace('_', ' ', substr((string) strrchr('/'.$tz, '/'), 1));
    }

    /** "06:30 IST", or "14:30 IST in winter, 13:30 IST in summer" for a city that changes its clocks; a range with $to. */
    public static function istAllYear(string $from, string $tz, ?string $to = null): string
    {
        $f = fn (string $day) => implode('–', array_map(fn ($t) => (new DateTimeImmutable($day.' '.$t, new DateTimeZone($tz)))
            ->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('H:i'), array_filter([$from, $to])));
        [$winter, $summer] = [$f('2026-01-15'), $f('2026-07-15')];

        return $winter === $summer ? $winter.' IST' : $winter.' IST in winter, '.$summer.' IST in summer';
    }

    /** An anchor's instant on its own local date (Y-m-d), or null when that is not one of its days. */
    private static function anchorAt(array $a, string $date): ?DateTimeImmutable
    {
        $tz = new DateTimeZone($a['tz']);
        $d = new DateTimeImmutable($date.' 00:00', $tz);
        if (! in_array((int) $d->format('N'), $a['days'], true)) {
            return null;
        }
        $at = $a['at'] === 'mcx_close' ? self::mcxClose($d->setTime(12, 0)->setTimezone(new DateTimeZone('UTC'))) : $a['at'];
        [$h, $m] = array_map('intval', explode(':', $at));

        return $d->setTime($h, $m);
    }

    /**
     * [start ms, end ms] of window $id on rule day $date (Y-m-d in zone $tz): the instance that starts on that date
     * there; $minutes = the rule's own length for a window that has one. Null = no window that day. Same answer as
     * session_catalog.resolve (cross-language test).
     */
    public static function resolve(string $id, string $date, string $tz, ?int $minutes = null): ?array
    {
        $w = self::namedWindow($id);
        if ($w === null) {
            return null;
        }
        $rz = new DateTimeZone($tz);
        $a = isset($w['world']) ? ['tz' => $w['tz'], 'at' => $w['start'], 'days' => $w['days']] : self::catalog()['named']['anchors'][$w['from']];
        $start = null;
        foreach ([-1, 0, 1] as $k) {
            $d = (new DateTimeImmutable($date.' 12:00', $rz))->modify("{$k} day")->format('Y-m-d');
            $s = self::anchorAt($a, $d);
            if ($s !== null && $s->setTimezone($rz)->format('Y-m-d') === $date) {
                $start = $s;
                break;
            }
        }
        if ($start === null) {
            return null;
        }
        if (isset($w['world'])) {
            $wz = new DateTimeZone($w['tz']);
            $loc = $start->setTimezone($wz);
            [$eh, $em] = array_map('intval', explode(':', $w['end']));
            $end = $loc->setTime($eh, $em);
            if ($end <= $loc) {
                $end = $end->modify('+1 day');
            }
        } elseif (isset($w['minutes'])) {
            $end = $start->modify('+'.($minutes ?: (int) $w['minutes']).' minutes');
        } else {
            $b = self::catalog()['named']['anchors'][$w['to']];
            $d0 = $start->setTimezone(new DateTimeZone($b['tz']));
            $end = null;
            for ($k = 0; $k < 5 && $end === null; $k++) {
                $e = self::anchorAt($b, $d0->modify("+{$k} day")->format('Y-m-d'));
                if ($e !== null && $e > $start) {
                    $end = $e;
                }
            }
            if ($end === null) {
                return null;
            }
        }
        if ($minutes && ! isset($w['minutes'])) {  // the first N minutes of any session (owner 28 Dec 2026: "first 3 hours of London")
            $cut = $start->modify('+'.$minutes.' minutes');
            $end = $cut < $end ? $cut : $end;
        }

        return [$start->getTimestamp() * 1000, $end->getTimestamp() * 1000];
    }

    /** Plain words of a window on a date in the rule's zone, e.g. "Tokyo initial balance (19:00–20:00 New York)". */
    public static function describe(string $id, string $date, string $tz, ?int $minutes = null): string
    {
        $w = self::namedWindow($id);
        $r = self::resolve($id, $date, $tz, $minutes);
        $name = ($w['name'] ?? $id).(isset($w['minutes']) ? ' ('.($minutes ?: $w['minutes']).' min)' : ($minutes ? ', its first '.($minutes % 60 === 0 ? ($minutes / 60).' '.($minutes === 60 ? 'hour' : 'hours') : $minutes.' minutes') : ''));
        if ($r === null) {
            return $name;
        }
        $z = new DateTimeZone($tz);
        $f = fn (int $ms) => (new DateTimeImmutable('@'.intdiv($ms, 1000)))->setTimezone($z)->format('H:i');
        $city = ['Asia/Kolkata' => 'IST', 'UTC' => 'UTC'][$tz] ?? str_replace('_', ' ', substr((string) strrchr('/'.$tz, '/'), 1));

        $ist = $tz === 'Asia/Kolkata' ? '' : ' = '.(new DateTimeImmutable('@'.intdiv($r[0], 1000)))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('H:i')
            .'–'.(new DateTimeImmutable('@'.intdiv($r[1], 1000)))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('H:i').' IST';

        return $name.' (now '.$f($r[0]).'–'.$f($r[1]).' '.$city.$ist.')';
    }

    /** A rule window as clock times in the rule's zone: {from, to} as is, or a named window as it falls today (or $date). */
    public static function clock(array $window, string $tz, ?string $date = null): ?array
    {
        if (! isset($window['session'])) {
            return isset($window['from'], $window['to']) ? ['from' => $window['from'], 'to' => $window['to']] : null;
        }
        $z = new DateTimeZone($tz);
        $date ??= self::nextDayWith((string) $window['session'], $tz);
        $r = self::resolve((string) $window['session'], $date, $tz, isset($window['minutes']) ? (int) $window['minutes'] : null);
        if ($r === null) {
            return null;
        }
        $f = fn (int $ms) => (new DateTimeImmutable('@'.intdiv($ms, 1000)))->setTimezone($z)->format('H:i');
        if (($window['part'] ?? null) === 'after') {  // from its end to the end of the trading day
            return ['from' => $f($r[1]), 'to' => self::clock(['session' => self::dayWindow(self::namedWindow((string) $window['session'])['sets'][0])], $tz)['to'] ?? $f($r[1])];
        }

        return ['from' => $f($r[0]), 'to' => $f($r[1])];
    }

    /**
     * " (04:30–05:30 IST)" for clock times in zone $tz (owner 17 Dec 2026: every time shown also in IST, in brackets);
     * empty when $tz is IST already. Converted on today's (weekday) date, so it follows daylight saving.
     */
    public static function inIst(string $from, ?string $to, string $tz): string
    {
        if ($tz === 'Asia/Kolkata') {
            return '';
        }
        $z = new DateTimeZone($tz);
        $date = self::nextWeekday((new DateTimeImmutable('now', $z))->format('Y-m-d'), $tz);
        $ist = new DateTimeZone('Asia/Kolkata');
        $f = fn (string $hm) => (new DateTimeImmutable($date.' '.$hm, $z))->setTimezone($ist)->format('H:i');

        return ' ('.$f($from).($to !== null ? '–'.$f($to) : '').' IST)';
    }

    /** Today, or the next day in that zone on which the window starts (a Friday has no Globex open, a weekend no Tokyo). */
    private static function nextDayWith(string $id, string $tz): string
    {
        $d = new DateTimeImmutable('now', new DateTimeZone($tz));
        for ($k = 0; $k < 8; $k++) {
            $date = $d->modify("+{$k} day")->format('Y-m-d');
            if (self::resolve($id, $date, $tz) !== null) {
                return $date;
            }
        }

        return $d->format('Y-m-d');
    }

    /** Today, or the next Monday–Friday in that zone (a weekend has no session to show). */
    private static function nextWeekday(string $date, string $tz): string
    {
        $d = new DateTimeImmutable($date.' 12:00', new DateTimeZone($tz));
        while ((int) $d->format('N') > 5) {
            $d = $d->modify('+1 day');
        }

        return $d->format('Y-m-d');
    }

    /** Words for a rule's named window, today's times in its zone (a weekday), e.g. "Tokyo initial balance (60 min) (now 19:00–20:00 New York)". */
    public static function words(array $window, string $tz): string
    {
        $date = self::nextDayWith((string) $window['session'], $tz);
        if (($window['part'] ?? null) === 'after' && ($c = self::clock($window, $tz)) !== null) {
            return 'the rest of the day after '.self::spoken(self::namedWindow((string) $window['session'])['name'])." (now {$c['from']}–{$c['to']} ".self::city($tz).self::inIst($c['from'], $c['to'], $tz).')';
        }

        return self::describe((string) $window['session'], $date, $tz, isset($window['minutes']) ? (int) $window['minutes'] : null);
    }

    /**
     * The catalog session a clock window means (owner 28 Dec 2026: "globally like session management"; THUMB RULE SC-1 R17):
     * the whole session when their overlap is at least 75 % of both together ("19:00–03:00" New York = the
     * Asian session), or the first part of a session when the window starts within 30 minutes of its open and ends inside it
     * ("02:30–06:00" = the first 3 hours of London). Today's clock times in $tz; null when no session fits.
     *
     * @return array{session: string, minutes?: int}|null
     */
    public static function matchWindow(string $from, string $to, string $tz, ?string $market): ?array
    {
        $min = fn (string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        $span = function (string $a, string $b) use ($min): array {
            $f = $min($a);
            $t = $min($b);

            return [$f, $t + ($t <= $f ? 1440 : 0)];
        };
        [$f, $t] = $span($from, $to);
        $best = null;
        foreach (self::namedWindows($market) as $s) {
            $c = self::clock(['session' => $s['id']], $tz);
            if ($c === null) {
                continue;
            }
            [$a, $b] = $span($c['from'], $c['to']);
            foreach ([0, 1440, -1440] as $shift) {  // a session that opens just before midnight against a window just after it
                [$a2, $b2] = [$a + $shift, $b + $shift];
                $share = max(0, min($t, $b2) - max($f, $a2)) / max(1, max($t, $b2) - min($f, $a2));
                if ($share >= 0.75 && ($best === null || $share > $best[0])) {
                    $best = [$share, ['session' => $s['id']]];
                }
                if (abs($f - $a2) <= 30 && $t > $a2 && $t < $b2 && isset($s['minutes']) === false) {
                    $part = 0.5 + 0.49 * (1 - abs($f - $a2) / 30);  // a first part, ranked below an exact whole session
                    if ($best === null || $part > $best[0]) {
                        $best = [$part, ['session' => $s['id'], 'minutes' => $t - $a2]];
                    }
                }
            }
        }

        return $best[1] ?? null;
    }
}
