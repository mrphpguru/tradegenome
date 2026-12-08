<?php

namespace App\Domain\MarketData\Services;

use Carbon\CarbonImmutable;

/**
 * Which quarterly expiries an options policy's "Also store quarterly" adds (owner, 8 Dec 2026: "First quarter Jan Feb
 * Mar; when March starts it will auto start the next quarter along with the current").
 *
 * A quarterly expiry is the last listed expiry of March, June, September or December — read from the broker's own
 * contract list, never typed in. In the quarter's first two months: that quarter's expiry. In its last month: that
 * quarter's (until it passes) AND the next quarter's. Pure; the caller passes the listed expiries and today.
 */
final class QuarterlyExpiries
{
    /**
     * @param  list<string>  $listed  Y-m-d expiries listed today or later, any order
     * @return list<string>  Y-m-d, nearest first
     */
    public static function pick(array $listed, CarbonImmutable $today): array
    {
        $byMonth = [];
        foreach ($listed as $d) {
            $d = substr((string) $d, 0, 10);
            if ($d < $today->toDateString()) {
                continue;
            }
            $ym = substr($d, 0, 7);
            $byMonth[$ym] = max($byMonth[$ym] ?? $d, $d);   // the month's last expiry = its monthly
        }

        $qEnd = $today->startOfMonth()->setMonth((int) (ceil($today->month / 3) * 3));
        $want = [$qEnd];
        if ($today->month === $qEnd->month) {
            $want[] = $qEnd->addMonthsNoOverflow(3);   // the quarter's last month: the next quarter too
        }

        $out = [];
        foreach ($want as $m) {
            $d = $byMonth[$m->format('Y-m')] ?? null;
            if ($d !== null) {
                $out[] = $d;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * "Also store monthly" (owner, 8 Dec 2026): this month's monthly expiry (until it passes) and next month's — the
     * insurance leg of an options position lives on these and rolls from one to the next.
     *
     * @param  list<string>  $listed
     * @return list<string>
     */
    public static function monthly(array $listed, CarbonImmutable $today): array
    {
        $byMonth = [];
        foreach ($listed as $d) {
            $d = substr((string) $d, 0, 10);
            if ($d >= $today->toDateString()) {
                $byMonth[substr($d, 0, 7)] = max($byMonth[substr($d, 0, 7)] ?? $d, $d);
            }
        }
        $out = [];
        foreach ([$today->startOfMonth(), $today->startOfMonth()->addMonthNoOverflow()] as $m) {
            if (isset($byMonth[$m->format('Y-m')])) {
                $out[] = $byMonth[$m->format('Y-m')];
            }
        }

        return $out;
    }
}
