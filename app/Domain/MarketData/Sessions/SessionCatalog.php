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
}
