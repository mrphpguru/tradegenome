<?php

namespace App\Domain\PublicLab\Support;

use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategySearch;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Support\RuleEngine;
use App\Domain\Strategy\Support\TestRunTrades;
use App\Domain\Strategy\Support\VersionComparison;
use App\Domain\StrategyCompiler\Blocks\RuleChanges;
use App\Domain\StrategyCompiler\Blocks\SearchSpace;
use Illuminate\Support\Collection;

/**
 * The days of the final exam a version sat, beside the days it was tested on (owner 27 Dec 2026: "build it as seperate …
 * make those data usefull to come on conclusion"). A version sat an exam when a search started from it, or when it is one
 * of the rules that search examined. The trades are a test run of kind 'exam', never part of the backtest. Read only.
 */
final class ExamDays
{
    /** @return ?array{from: string, to: string, base: int, net: float, passed: ?bool, me: LabRuleDraft, other: ?LabRuleDraft, other_n: ?int, other_net: ?float} the newest exam of this version */
    public static function sat(LabRuleDraft $draft, Collection $family): ?array
    {
        $me = $family->firstWhere('strategy_version_id', $draft->strategy_version_id);
        if (! $me) {
            return null;
        }
        $same = fn (array $ir, LabRuleDraft $d) => app(RuleChanges::class)->between($ir, $d->ir) === [];
        $searches = StrategySearch::with('version')->whereHas('version', fn ($q) => $q->where('strategy_id', $me->version->strategy_id))
            ->whereNotNull('exam_from')->where('market', $me->ir['market'] ?? '')->latest('id')->get()
            ->filter(fn ($s) => isset($s->result['exam']['base']));  // an exam nobody reached has no days to show
        foreach ($searches as $s) {
            $out = ['from' => $s->exam_from->toDateString(), 'to' => $s->exam_to->toDateString(), 'base' => $s->version->version_number, 'me' => $me];
            $tries = collect($s->result['exam']['tries'] ?? [])->sortByDesc(fn ($t) => $t[1])
                ->map(fn ($t) => ['ir' => SearchSpace::rule($s->plan['ir'], $s->plan['settings'], array_column($s->result['tests'][$t[0]]['c'], 1, 0)), 'net' => (float) $t[1], 'ok' => (bool) $t[2]]);
            $base = $family->firstWhere('strategy_version_id', $s->strategy_version_id);
            if ($me->is($base)) {
                $other = null;
                $try = $tries->first(function ($t) use ($family, $same, $me, &$other) {
                    return ($other = $family->first(fn ($d) => ! $d->is($me) && $same($t['ir'], $d))) !== null;
                });

                return $out + ['net' => (float) $s->result['exam']['base'], 'passed' => null, 'other' => $other, 'other_n' => $other?->version->version_number, 'other_net' => $try['net'] ?? null];
            }
            if ($mine = $tries->first(fn ($t) => $same($t['ir'], $me))) {
                return $out + ['net' => $mine['net'], 'passed' => $mine['ok'], 'other' => $base, 'other_n' => $s->version->version_number, 'other_net' => (float) $s->result['exam']['base']];
            }
        }

        return null;
    }

    /** The version's exam run over exactly these days by today's rule engine: the finished one, else the one that waits or failed. */
    public static function run(LabRuleDraft $draft, string $from, string $to): ?StrategyTestRun
    {
        $runs = StrategyTestRun::withChanges()->with('version')->where('strategy_version_id', $draft->strategy_version_id)->where('kind', StrategyTestRun::EXAM)
            ->where('market', $draft->ir['market'] ?? '')->whereDate('from_date', $from)->whereDate('to_date', $to)->latest('id')->get()
            ->reject(fn ($r) => RuleEngine::outdated($r));

        return $runs->firstWhere('status', TestRunStatus::Done) ?? $runs->first();
    }

    /** @return ?array<string, mixed> what the page shows; null when this version sat no exam */
    public function of(LabRuleDraft $draft): ?array
    {
        $family = StrategyFamily::of($draft);
        $x = self::sat($draft, $family);
        if (! $x) {
            return null;
        }
        $n = $x['me']->version->version_number;
        $run = self::run($x['me'], $x['from'], $x['to']);
        $theirs = $x['other'] ? self::run($x['other'], $x['from'], $x['to']) : null;
        $out = ['n' => $n, 'other' => $x['other_n'], 'dates' => SearchReport::range($x['from'], $x['to']), 'net' => $x['net'], 'other_net' => $x['other_net'], 'passed' => $x['passed'],
            'waits' => collect([$run, $theirs])->contains(fn ($r) => in_array($r?->status, [TestRunStatus::Queued, TestRunStatus::Running], true)), 'error' => $run?->status === TestRunStatus::Failed ? $run->error : null,
            'ask' => ! $run || $run->status === TestRunStatus::Failed || ($x['other'] && (! $theirs || $theirs->status === TestRunStatus::Failed)), 'read' => null, 'runs' => []];
        $test = StrategyFamily::runs(collect([$x['me']]))->first();
        if ($run?->status !== TestRunStatus::Done || $test?->status !== TestRunStatus::Done) {
            return $out;
        }
        $before = $this->part($test, $x['me']->ir, null, $x['from']);
        $exam = $this->part($run, $x['me']->ir, $x['from'], null);
        if ($exam['trades'] === []) {
            return $out;
        }
        $rival = $theirs?->status === TestRunStatus::Done ? $this->part($theirs, $x['other']->ir, $x['from'], null) : null;
        $test2 = $x['other'] ? StrategyFamily::runs(collect([$x['other']]))->first() : null;
        $rivalBefore = $rival && $test2?->status === TestRunStatus::Done ? $this->part($test2, $x['other']->ir, null, $x['from']) : null;
        $rows = $this->rows($before, $exam);

        return ['read' => [
            'unit' => $exam['unit'], 'count' => count($exam['trades']), 'before_count' => count($before['trades']), 'rows' => $rows,
            'verdict' => self::verdict($n, $exam['net'], $rows),
            'why' => self::why($rows, $exam),
            'rival' => $rival ? ['net' => $rival['net'], 'fall' => $rival['fall'], 'count' => count($rival['trades']), 'says' => self::against($n, $x['other_n'], $exam, $rival)] : null,
            'fall' => $exam['fall'],
            'chart' => $this->chart($before, $exam, $rivalBefore, $rival, $n, $x['other_n']),
        ], 'runs' => array_values(array_filter([$run, $rival ? $theirs : null])), 'waits' => $out['waits']] + $out;
    }

    /** The trades of a run inside [from, before), with their numbers. */
    private function part(StrategyTestRun $run, array $ir, ?string $from, ?string $before): array
    {
        $t = TestRunTrades::byDay($run, $ir);
        $trades = array_values(array_filter($t['trades'], fn ($x) => $x[1] !== null && ($from === null || $x[0] >= $from) && ($before === null || $x[0] < $before)));
        $days = array_values(array_unique(array_column($trades, 0)));
        $perMonth = array_count_values(array_map(fn ($d) => substr($d, 0, 7), $days));
        $need = SearchSpace::config()['checks']['month_days'];
        $months = array_keys(array_filter($perMonth, fn ($n) => $n >= $need));
        $v = VersionComparison::version($trades, $days, $months, null, null);
        $byDay = [];
        foreach ($trades as [$day, $net]) {
            $byDay[$day] = ($byDay[$day] ?? 0) + $net;
        }
        $best = $byDay;
        rsort($best);

        return ['unit' => $t['unit'], 'trades' => $trades, 'days' => $byDay, 'net' => $v['net'], 'won' => $v['won'], 'fall' => -$v['dip'],
            'each' => $trades ? $v['net'] / count($trades) : null, 'months' => array_combine($months, $v['months']),
            'rest' => $v['net'] - array_sum(array_filter(array_slice($best, 0, SearchSpace::config()['exam_reading']['without_best']), fn ($x) => $x > 0))];
    }

    /** @return list<array{key: string, label: string, before: string|float|null, exam: string|float|null, ok: ?bool}> the numbers a conclusion rests on; ok null = only told */
    private function rows(array $b, array $e): array
    {
        $c = SearchSpace::config()['exam_reading'];
        $some = $b['trades'] !== [];
        $good = fn (array $m) => count(array_filter($m, fn ($v) => $v > 0));

        return array_values(array_filter([
            ['key' => 'net', 'label' => 'Result after costs', 'before' => $some ? $b['net'] : null, 'exam' => $e['net'], 'ok' => $e['net'] > 0],
            ['key' => 'each', 'label' => 'Average trade', 'before' => $b['each'], 'exam' => $e['each'], 'ok' => $e['each'] > 0 && (! $some || $e['each'] >= $c['keep_pace'] * $b['each'])],
            ['key' => 'fall', 'label' => 'Worst fall', 'before' => $some ? $b['fall'] : null, 'exam' => $e['fall'], 'ok' => $some ? $e['fall'] <= $c['fall_times'] * $b['fall'] : null],
            $e['months'] ? ['key' => 'months', 'label' => 'Months that earned', 'before' => $b['months'] ? $good($b['months']).' of '.count($b['months']) : null,
                'exam' => $good($e['months']).' of '.count($e['months']), 'ok' => $good($e['months']) * 2 > count($e['months'])] : null,
            ['key' => 'rest', 'label' => 'Without its '.$c['without_best'].' best days', 'before' => $some ? $b['rest'] : null, 'exam' => $e['rest'], 'ok' => $e['rest'] > 0],
            ['key' => 'won', 'label' => 'Trades won', 'before' => $some ? $b['won'].'%' : null, 'exam' => $e['won'].'%', 'ok' => null],
        ]));
    }

    /** @return array{tone: string, text: string} */
    private static function verdict(int $n, float $net, array $rows): array
    {
        return match (true) {
            $net <= 0 => ['tone' => 'bad', 'text' => "Version {$n} lost money on the new days."],
            collect($rows)->contains('ok', false) => ['tone' => 'open', 'text' => "Version {$n} earned on the new days too, but it is not proven yet."],
            default => ['tone' => 'good', 'text' => "Version {$n} held up on the new days."],
        };
    }

    /** The weak spots in one or two sentences. */
    private static function why(array $rows, array $e): string
    {
        $bad = collect($rows)->where('ok', false)->pluck('key');
        $lost = array_keys(array_filter($e['months'], fn ($v) => $v <= 0));
        $out = [];
        if ($e['net'] > 0 && $bad->contains('rest')) {
            $out[] = 'The profit comes from a few good days: without the best '.SearchSpace::config()['exam_reading']['without_best'].' it would have lost.';
        }
        if ($bad->contains('each') && $e['net'] > 0) {
            $out[] = 'A trade earned much less than in the backtest.';
        }
        if ($bad->contains('fall')) {
            $out[] = 'It fell much further than in the backtest.';
        }
        if ($bad->contains('months') && $lost) {
            $out[] = 'On these days '.collect($lost)->map(fn ($m) => VersionComparison::day($m.'-01', 'F'))->join(', ', ' and ').' lost money.';
        }

        return implode(' ', $out);
    }

    /** "Version 3 earned more, version 5 fell less …" by the owner's rule: the most profit for the smallest worst fall. */
    private static function against(int $n, int $m, array $me, array $them): string
    {
        $more = $me['net'] >= $them['net'] ? $n : $m;
        $less = $me['fall'] <= $them['fall'] ? $n : $m;
        $ahead = $me['net'] - $me['fall'] >= $them['net'] - $them['fall'] ? $n : $m;

        return $more === $less ? "Version {$more} earned more and fell less, so it did better."
            : "Version {$more} earned more, version {$less} fell less. Taking the worst fall off the profit, version {$ahead} did better.";
    }

    /** What strategy-search.js draws: [this version's rival, this version] per day, backtest then exam. */
    private function chart(array $before, array $exam, ?array $rivalBefore, ?array $rival, int $n, ?int $m): array
    {
        $pairs = function (array $a, ?array $b) {
            $days = array_unique([...array_keys($a['days']), ...array_keys($b['days'] ?? [])]);
            sort($days);

            return array_map(fn ($d) => [round($b['days'][$d] ?? 0), round($a['days'][$d] ?? 0)], $days);
        };
        $two = $rival && $rivalBefore;
        $first = array_key_first($before['days']) ?? array_key_first($exam['days']);

        return ['learn' => $pairs($before, $two ? $rivalBefore : null), 'exam' => $pairs($exam, $two ? $rival : null), 'base' => $two ? 'version '.$m : null, 'win' => 'version '.$n,
            'names' => ['backtest', 'exam days'], 'from' => VersionComparison::day($first), 'to' => VersionComparison::day((string) array_key_last($exam['days']), 'j M Y')];
    }
}
