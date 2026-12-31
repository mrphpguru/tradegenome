<?php

namespace App\Domain\Strategy\Support;

use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\StrategyCompiler\Blocks\PerpRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * A test run's trades as Sentinel wrote them (result trade_list, else its full result file run-<id>.json), each with
 * its chart Story link (SB-3 §4c). R for chart rules; ₹ after charges for option legs (net_inr). Read only: the
 * drafts control panel and the builder's Step 5 show the same rows.
 */
final class TestRunTrades
{
    private const ENDS = ['target' => 'Target', 'stop' => 'Stop', 'time' => 'Time exit', 'session_end' => 'Time exit', 'eod' => 'Day end',
        'open_min' => 'Open long enough', 'flip' => 'Signal flipped', 'profit_inr' => 'Profit reached', 'loss_inr' => 'Loss reached',
        'profit_pct_of_premium' => 'Profit reached', 'loss_pct_of_premium' => 'Loss reached', 'lock_inr' => 'Profit lock', 'lock_pct_of_premium' => 'Profit lock',
        'leg_stops' => 'Leg stops', 'leg_close' => 'Leg stop closed all', 'legs_done' => 'Every leg closed', 'before_expiry_days' => 'Before expiry', 'expiry' => 'Expiry',
        'taken_back' => 'Taken back', 'closed' => 'Closed by the rule'];

    /** A run's full result as Sentinel wrote it. */
    public static function file(int $runId): string
    {
        return storage_path('bot-sentinel/strategy-test-runs/run-'.$runId.'.json');
    }

    /** The trades with a result, oldest first. */
    public static function raw(StrategyTestRun $run): array
    {
        return array_values(array_filter(self::stored($run), fn ($t) => isset($t['r']) || isset($t['net_inr'])));
    }

    /**
     * The run's result with the period its prices really cover: an option test asks for a window our stored chains may not
     * fill, and a day it could not price is not a tested day. from_ms / to_ms move in past the unpriced days at each end;
     * missed_days of asked_days had no usable option prices. A chart rule's period already starts where its candles do.
     */
    public static function tested(StrategyTestRun $run): array
    {
        $res = $run->result ?? [];
        $list = isset($res['money'], $res['from_ms'], $res['to_ms']) ? self::stored($run) : [];
        $day = fn (array $t) => CarbonImmutable::createFromTimestampMs((int) $t['entry_ms'])->timezone('Asia/Kolkata')->startOfDay();
        $priced = array_values(array_filter($list, fn ($t) => isset($t['net_inr'])));
        if ($priced === []) {
            return $res;
        }
        if (! isset($list[0]['net_inr'])) {
            $res['from_ms'] = max((int) $res['from_ms'], $day($priced[0])->getTimestampMs());
        }
        if (! isset(end($list)['net_inr'])) {
            $res['to_ms'] = min((int) $res['to_ms'], $day(end($priced))->addDay()->getTimestampMs());
        }
        $days = fn (array $ts) => array_unique(array_map(fn ($t) => $day($t)->toDateString(), $ts));
        $all = $days($list);

        return ['asked_days' => count($all), 'missed_days' => count(array_diff($all, $days($priced)))] + $res;
    }

    /**
     * Each trade as [day, result, how it ended], for comparing runs day by day (mockup 128); result null = a setup the test
     * could not price. The result is in ₹ for option legs, in the rule's wallet when it has a trade size (each trade risks the
     * same money, nothing compounds), else in R. from / to = the first tested day and the day the data ends (not itself tested).
     *
     * @return array{unit: string, from: string, to: string, trades: list<array{0: string, 1: ?float, 2: string}>}
     */
    public static function byDay(StrategyTestRun $run, array $ir): array
    {
        $money = is_array($ir['money'] ?? null) && PerpRules::errors($ir['money']) === [] ? $ir['money'] : null;
        $tz = (string) ($ir['tz'] ?? 'Asia/Kolkata');

        return Cache::remember('test-run-days:1:'.$run->id.':'.$run->updated_at?->timestamp.':'.md5(json_encode([$money, $tz])), now()->addDays(30), function () use ($run, $money, $tz) {
            $day = fn ($ms) => CarbonImmutable::createFromTimestampMs((int) $ms)->timezone($tz)->toDateString();
            $run = array_key_exists('result', $run->getAttributes()) ? $run : StrategyTestRun::withChanges()->find($run->id);
            $list = self::stored($run);
            $res = $run->result ?? [];
            $inr = isset($res['money']) || array_filter($list, fn ($t) => isset($t['net_inr'])) !== [];
            $each = $money && ! $inr ? PerpRules::riskOf($money) : 1.0;

            return ['unit' => $inr ? '₹' : ($money ? (string) PerpRules::wallet($money['wallet'])['symbol'] : 'R'),
                'from' => $day($res['from_ms'] ?? $list[0]['entry_ms'] ?? 0),
                'to' => $day($res['to_ms'] ?? (end($list)['entry_ms'] ?? 0) + 86_400_000),
                'trades' => array_map(fn ($t) => [$day($t['entry_ms']), isset($t[$inr ? 'net_inr' : 'r']) ? round((float) $t[$inr ? 'net_inr' : 'r'] * $each, 4) : null,
                    (string) ($t['position_exit'] ?? $t['exit_kind'] ?? '')], $list)];
        });
    }

    /** Every setup as stored, oldest first; one an option test could not price has no result. */
    private static function stored(StrategyTestRun $run): array
    {
        $list = $run->result['trade_list'] ?? null;
        if (! is_array($list) && $run->status === TestRunStatus::Done) {
            $file = self::file($run->id);
            $list = is_file($file) ? (json_decode((string) file_get_contents($file), true)['trade_list'] ?? null) : null;
        }

        return collect(is_array($list) ? $list : [])->filter(fn ($t) => is_array($t) && isset($t['entry_ms']))->sortBy('entry_ms')->values()->all();
    }

    /** @return list<array{when: string, side: string, entry: mixed, stop: mixed, exit: mixed, ended: string, r: ?float, inr: ?float, story: ?string}> */
    public static function rows(StrategyTestRun $run): array
    {
        return self::shape(self::raw($run), $run->version, (string) $run->market, $run->id);
    }

    /**
     * Raw trades as Sentinel wrote them (a test's, the paper record's, a live leg trade's) → the rows every page shows.
     *
     * @return list<array<string, mixed>>
     */
    public static function shape(array $raw, ?StrategyVersion $version, string $market, ?int $run = null): array
    {
        $what = self::positionName($version);

        return collect($raw)->map(function ($t) use ($version, $market, $run, $what) {
                $kind = (string) ($t['position_exit'] ?? $t['exit_kind'] ?? '');

                return [
                    'when' => CarbonImmutable::createFromTimestampMs((int) $t['entry_ms'])->timezone('Asia/Kolkata')->format('j M, g:i A'),
                    'side' => $what ?? ucfirst((string) ($t['side'] ?? '')),  // option legs: what was traded, not the chart's direction
                    'entry' => $t['entry'] ?? '—',
                    'stop' => $t['stop'] ?? '—',
                    'exit' => $t['exit'] ?? '—',
                    'ended' => self::ENDS[$kind] ?? ucfirst(str_replace('_', ' ', $kind)),
                    'r' => isset($t['r']) ? (float) $t['r'] : null,
                    'ms' => (int) $t['entry_ms'],
                    'legs' => LegWords::of($t['legs'] ?? []),
                    'dir' => (string) ($t['side'] ?? ''),
                    'net_pts' => $t['net_pts'] ?? null,
                    'ses' => $t['ses'] ?? null,
                    'inr' => isset($t['net_inr']) ? (float) $t['net_inr'] : null,
                    'charges' => isset($t['charges_inr']) ? (float) $t['charges_inr'] : null,
                    'margin' => isset($t['margin_inr']) ? (float) $t['margin_inr'] : null,
                    'gap' => isset($t['check_gap_min']) ? (int) $t['check_gap_min'] : null,
                    // made by Sentinel's builder job, not a chart viewer (speed rule; owner 24 Dec 2026)
                    'story' => isset($t['conf_ms']) ? ['path' => route('system.builder-story', array_filter(['version' => $version?->id,
                        'conf' => (int) $t['conf_ms'], 'market' => $market, 'run' => $run]), false), 'port' => null] : null,
                ];
            })->all();
    }

    /** A rule with option legs: its position's name (the template, e.g. "Short straddle"), else "Options (2 legs)"; null for chart rules. */
    private static function positionName(?StrategyVersion $version): ?string
    {
        $pos = $version?->ir['position'] ?? null;
        if (! is_array($pos) || ($pos['instrument'] ?? 'chart') === 'chart') {
            return null;
        }
        $t = isset($pos['template']) ? \App\Domain\StrategyCompiler\Blocks\OptionCatalog::template((string) $pos['template']) : null;
        $n = count($pos['legs'] ?? []);

        return $t['name'] ?? 'Options ('.$n.' leg'.($n === 1 ? '' : 's').')';
    }
}
