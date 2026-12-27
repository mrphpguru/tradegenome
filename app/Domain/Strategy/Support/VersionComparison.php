<?php

namespace App\Domain\Strategy\Support;

use App\Domain\Strategy\Models\StrategyTestRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The versions of one strategy side by side (mockup 128, owner 26 Dec 2026), only on the days every one of them was
 * tested: inside all their test periods, without a day one of them could not price. Read only, worked out from the
 * trades of finished official tests (TestRunTrades::byDay, kept per run).
 */
final class VersionComparison
{
    /** Results this close, as a share of best to worst, are called the same. */
    private const TIE = 0.05;

    private const POINTS = 120;

    private const MONTHS = 12;

    private const LOSS_LIMIT = ['loss_inr', 'loss_pct_of_premium'];

    /**
     * @param  list<array{n: int, run: StrategyTestRun, ir: array}>  $versions  oldest first, each with a finished official test
     * @param  array<string, float|int>  $moves  day => the market's move from open to close (Sentinel's test result day_moves)
     * @return ?array{unit: string, from: string, to: string, days: int, big_days: ?int, big_from: ?float, limit: ?string, months: list<string>, best: list<int>, worst: int, versions: array<int, array<string, mixed>>}
     */
    public static function of(array $versions, array $moves = []): ?array
    {
        $tests = [];
        foreach ($versions as $v) {
            $tests[$v['n']] = TestRunTrades::byDay($v['run'], $v['ir']);
        }
        if (count($tests) < 2 || count(array_unique(array_column($tests, 'unit'))) > 1) {
            return null;
        }
        $shared = self::sharedDays($tests);
        $kept = array_map(fn ($t) => array_values(array_filter($t['trades'], fn ($x) => $x[1] !== null && $shared($x[0]))), $tests);
        $days = collect($kept)->flatten(1)->pluck(0)->unique()->sort()->values()->all();
        if ($days === []) {
            return null;
        }
        $months = array_values(array_unique(array_map(fn ($d) => substr($d, 0, 7), $days)));
        $months = array_slice($months, -self::MONTHS);
        $big = self::bigDays($days, $moves);
        $ends = collect($kept)->flatten(1)->pluck(2);
        $limit = $ends->intersect(self::LOSS_LIMIT)->isNotEmpty() ? self::LOSS_LIMIT : ($ends->contains('stop') ? ['stop'] : null);
        $out = array_map(fn ($ts) => self::version($ts, $days, $months, $big, $limit), $kept);
        $nets = array_column($out, 'net', null);
        $nets = array_combine(array_keys($out), $nets);
        [$hi, $lo] = [max($nets), min($nets)];

        return ['unit' => reset($tests)['unit'], 'from' => $days[0], 'to' => end($days), 'days' => count($days),
            'big_days' => $big === null ? null : count($big), 'big_from' => $big === null ? null : min(array_map(fn ($d) => abs($moves[$d]), $big)),
            'limit' => $limit === null ? null : ($limit === ['stop'] ? 'Closed by the stop' : 'Closed by the loss limit'),
            'months' => $months, 'best' => array_keys(array_filter($nets, fn ($v) => $hi - $v <= self::TIE * ($hi - $lo) && ($hi > 0) === ($v > 0))),
            'worst' => (int) array_search($lo, $nets, true), 'versions' => $out];
    }

    /** What one change did on its own: the total of its check minus the version it was made on, on the days all of them share. */
    public static function effect(array $base, array $check, array $others): ?float
    {
        if ($base['unit'] !== $check['unit']) {
            return null;
        }
        $shared = self::sharedDays([$base, $check, ...$others]);
        $net = fn (array $t) => array_sum(array_map(fn ($x) => $shared($x[0]) ? (float) $x[1] : 0.0, $t['trades']));

        return $net($check) - $net($base);
    }

    /** "No version makes money yet. Versions 2 and 3 lose least, and version 4 loses most." */
    public static function verdict(array $c): string
    {
        $name = fn (array $ns) => (count($ns) > 1 ? 'Versions ' : 'Version ').Str::of(implode(', ', $ns))->replaceLast(', ', ' and ');
        $many = count($c['best']) > 1;
        $two = count($c['versions']) === 2;
        $worst = $c['versions'][$c['worst']];
        $all = count($c['best']) === count($c['versions']);
        if ($c['versions'][$c['best'][0]]['net'] <= 0) {
            return 'No version makes money yet. '.($all ? 'They all lose about the same.'
                : ($two ? $name($c['best']).' loses less than version '.$c['worst'].'.'
                    : $name($c['best']).($many ? ' lose' : ' loses').' least, and version '.$c['worst'].' loses most.'));
        }

        return $all ? 'All versions make about the same.'
            : $name($c['best']).($many ? ' make' : ' makes').($two ? ' more' : ' the most').', and version '.$c['worst'].($worst['net'] <= 0 ? ' loses'.($two ? '' : ' most') : ' makes '.($two ? 'less' : 'least')).'.';
    }

    /** "loses least", "makes most", "newest" or "first" under a version's button. */
    public static function tag(array $c, int $n): string
    {
        $ns = array_keys($c['versions']);

        return match (true) {
            in_array($n, $c['best'], true) && count($c['best']) < count($ns) => $c['versions'][$n]['net'] > 0 ? 'makes most' : 'loses least',
            $n === end($ns) => 'newest',
            $n === $ns[0] => 'first',
            default => '',
        };
    }

    private static function sharedDays(array $tests): callable
    {
        $from = max(array_column($tests, 'from'));
        $to = min(array_column($tests, 'to'));
        $gaps = [];
        foreach ($tests as $t) {
            foreach ($t['trades'] as $x) {
                if ($x[1] === null) {
                    $gaps[$x[0]] = true;
                }
            }
        }

        return fn (string $day) => $day >= $from && $day < $to && ! isset($gaps[$day]);
    }

    /** The third of the days on which the market moved most; null when a day's move is not known. */
    private static function bigDays(array $days, array $moves): ?array
    {
        $known = array_intersect_key($moves, array_flip($days));
        if (count($days) < 9 || count($known) < count($days)) {
            return null;
        }
        uasort($known, fn ($a, $b) => abs($b) <=> abs($a));

        return array_slice(array_keys($known), 0, (int) round(count($days) / 3));
    }

    /** The numbers of some trades [day, result, how it ended] over these days. */
    public static function version(array $trades, array $days, array $months, ?array $big, ?array $limit): array
    {
        $byDay = [];
        foreach ($trades as [$day, $v]) {
            $byDay[$day] = ($byDay[$day] ?? 0) + $v;
        }
        $sum = $peak = $dip = 0.0;
        foreach ($trades as [, $v]) {
            $sum += $v;
            $peak = max($peak, $sum);
            $dip = min($dip, $sum - $peak);
        }
        $line = [0.0];
        foreach (array_chunk($days, max(1, (int) ceil(count($days) / self::POINTS))) as $part) {
            $line[] = end($line) + array_sum(array_intersect_key($byDay, array_flip($part)));
        }
        $vals = array_column($trades, 1);
        [$up, $down] = [array_filter($vals, fn ($v) => $v > 0), array_filter($vals, fn ($v) => $v <= 0)];
        $onBig = $big === null ? null : array_sum(array_intersect_key($byDay, array_flip($big)));

        return ['net' => $sum, 'trades' => $n = count($trades), 'won' => $n ? (int) round(100 * count($up) / $n) : null,
            'avg_win' => $up ? array_sum($up) / count($up) : null, 'avg_loss' => $down ? array_sum($down) / count($down) : null, 'dip' => $dip,
            'big' => $onBig, 'calm' => $big === null ? null : $sum - $onBig, 'line' => $line,
            'months' => array_map(fn ($m) => array_sum(array_filter($byDay, fn ($d) => str_starts_with($d, $m), ARRAY_FILTER_USE_KEY)), $months),
            'limited' => $limit === null ? null : count(array_filter($trades, fn ($t) => in_array($t[2], $limit, true)))];
    }

    public static function day(string $day, string $format = 'j M'): string
    {
        return CarbonImmutable::parse($day)->format($format);
    }
}
