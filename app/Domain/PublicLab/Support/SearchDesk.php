<?php

namespace App\Domain\PublicLab\Support;

use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Enums\SearchStatus;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategySearch;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Support\RuleEngine;
use App\Domain\Strategy\Support\TestRunTrades;
use App\Domain\StrategyCompiler\Blocks\OptionCatalog;
use App\Domain\StrategyCompiler\Blocks\OpenFor;
use App\Domain\StrategyCompiler\Blocks\RuleChanges;
use App\Domain\StrategyCompiler\Blocks\SearchSpace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * "Find a better version" (mockup 129, owner 26 Dec 2026), what is known before a search starts: which days it learns on,
 * which stay hidden for the exam, what earlier searches on the same days already tried. Read only.
 */
final class SearchDesk
{
    public function __construct(private readonly SearchSpace $space)
    {
    }

    /** The version's finished official test, when a search can start from it, made by today's engine: option legs or, since
     * 30 Dec 2026, a chart rule (every video rule; SearchSpace::chart). */
    public static function test(LabRuleDraft $draft): ?StrategyTestRun
    {
        $run = StrategyFamily::runs(StrategyFamily::of($draft)->where('strategy_version_id', $draft->strategy_version_id))->first();
        $run = $run?->status === TestRunStatus::Done ? $run->fresh() : null;

        return RuleEngine::outdated($run) ? null : $run;
    }

    /** The newest search from this version. */
    public static function latest(LabRuleDraft $draft): ?StrategySearch
    {
        return StrategySearch::where('strategy_version_id', $draft->strategy_version_id)->where('market', $draft->ir['market'] ?? '')->latest('id')->first();
    }

    /** @return Collection<int, StrategySearch> every finished search of this strategy on this market, without results */
    public static function before(LabRuleDraft $draft): Collection
    {
        return StrategySearch::with(['version', 'savedVersion'])->whereHas('version', fn ($q) => $q->where('strategy_id', $draft->version->strategy_id))
            ->where('market', $draft->ir['market'] ?? '')->where('status', SearchStatus::Done)->orderBy('id')
            ->get(['id', 'strategy_version_id', 'saved_version_id', 'market', 'status', 'tests', 'learn_from', 'learn_to', 'exam_from', 'exam_to', 'started_at', 'finished_at']);
    }

    /**
     * @return ?array{space: list<array<string, mixed>>, on: array<string, list<int>>, days: array<string, mixed>, used: int, further: bool, per_test: float, path: list<array{from: int, tests: int, to: ?int}>}
     */
    public function of(LabRuleDraft $draft): ?array
    {
        $run = self::test($draft);
        $space = $run ? $this->space->of($draft->ir) : [];
        $days = $space === [] ? null : $this->days($draft, $run, $before = self::before($draft));
        if ($days === null) {
            return null;
        }
        $made = $before->firstWhere('saved_version_id', $draft->strategy_version_id);  // this version came out of a search
        $lost = $before->where('strategy_version_id', $draft->strategy_version_id)->whereNull('saved_version_id')->isNotEmpty();
        $on = [];
        foreach ($space as $s) {
            $on[$s['id']] = ($s['group'] === 'settings' ? $made === null : $made !== null || $lost) ? array_keys($s['values']) : [];
        }
        $last = $before->where('tests', '>', 0)->last();
        $used = $before->where('learn_to', '>=', $days['from'])->sum('tests');

        return ['held' => $held = OpenFor::long($draft->ir), 'rounds' => SearchSpace::rounds($draft->ir), 'space' => $space, 'on' => $on, 'days' => $days, 'used' => $used, 'further' => $used > 0,
            'per_test' => $last?->started_at ? $last->started_at->diffInSeconds($last->finished_at, true) / $last->tests : ($held ? SearchSpace::config()['held'] : SearchSpace::config())['seconds_per_test'],
            'path' => self::path($draft, $before)];
    }

    /** The finished search that already tried exactly these values from this version on these days: running it again gives the same answer. */
    public static function already(LabRuleDraft $draft, array $on, array $days): ?StrategySearch
    {
        $on = array_filter($on);
        ksort($on);

        return StrategySearch::where('strategy_version_id', $draft->strategy_version_id)->where('market', $draft->ir['market'] ?? '')->where('status', SearchStatus::Done)
            ->whereDate('learn_from', $days['from'])->whereDate('learn_to', $days['to'])->latest('id')->get()
            ->first(function (StrategySearch $s) use ($on, $days) {
                $tried = array_filter(array_column($s->plan['settings'], 'chosen', 'id'));
                ksort($tried);

                return $tried == $on && ($s->plan['exam'] ?? null) == $days['exam'] && (int) ($s->result['engine'] ?? 1) === RuleEngine::version();
            });
    }

    /** How many tests these choices make: [one change at a time, mixed, small steps]; the last two are at most. */
    public static function count(array $space, array $on, ?array $rounds = null): array
    {
        $r = $rounds ?? SearchSpace::config()['rounds'];
        $live = array_filter($space, fn ($s) => ($on[$s['id']] ?? []) !== []);
        $one = array_sum(array_map(fn ($s) => count(array_diff($on[$s['id']], [$s['at']])), $live));
        $sizes = array_map(fn ($s) => count(array_unique([...$on[$s['id']], $s['at'] ?? -1])), $live);
        rsort($sizes);

        return [$one, count($live) > 1 ? min($r['mix'], array_product(array_slice($sizes, 0, $r['mix_settings']))) : 0, $one > 0 ? $r['near'] : 0];
    }

    /** The versions as [n, net, worst fall] over these days (Y-m-d, in order); one without prices on most of them is left out. */
    public static function versions(LabRuleDraft $draft, array $days): array
    {
        $family = StrategyFamily::of($draft);
        $runs = StrategyFamily::runs($family);
        $out = [];
        foreach ($family as $d) {
            $run = $runs->get($d->strategy_version_id);
            if ($run?->status !== TestRunStatus::Done) {
                continue;
            }
            $by = $gap = [];
            foreach (TestRunTrades::byDay($run, $d->ir)['trades'] as [$day, $net]) {
                $net === null ? $gap[$day] = true : $by[$day] = ($by[$day] ?? 0) + $net;
            }
            if (count(array_intersect($days, array_keys($gap))) > 0.15 * count($days)) {
                continue;
            }
            $sum = $peak = $fall = 0.0;
            foreach ($days as $day) {
                $sum += $by[$day] ?? 0;
                $peak = max($peak, $sum);
                $fall = max($fall, $peak - $sum);
            }
            $out[] = ['n' => $d->version->version_number, 'net' => round($sum), 'fall' => round($fall)];
        }

        return $out;
    }

    /**
     * The days: learning from the first day this version could be priced to where the sealed months begin (Sentinel
     * bench.windows), the sealed months are the exam. An exam works once: days an earlier search used are gone.
     */
    private function days(LabRuleDraft $draft, StrategyTestRun $run, Collection $before): ?array
    {
        $c = SearchSpace::config();
        $cut = CarbonImmutable::now('Asia/Kolkata')->subDay()->startOfDay();
        $sealed = $cut->subDays($c['sealed_days']);
        $priced = $missed = [];
        $byDay = TestRunTrades::byDay($run, $draft->ir);
        if (OptionCatalog::tradesChart($draft->ir['position'] ?? null)) {
            // a chart rule has a price on every day of its test, with a trade or without (30 Dec 2026): learn from the test's start
            $to = $sealed->subDay();
            foreach (SearchReport::weekdays(['from' => $byDay['from'], 'to' => $to->toDateString()]) as $d) {
                $priced[$d] = 1;
            }
        }
        foreach ($byDay['trades'] as [$day, $net]) {
            if ($day < $sealed->toDateString()) {
                $net === null ? $missed[$day] = 1 : $priced[$day] = 1;
            }
        }
        $priced = array_keys(array_diff_key($priced, $missed));
        if ($priced === []) {
            return null;
        }
        sort($priced);
        $to = $sealed->subDay();
        $to = $to->isWeekend() ? $to->previousWeekday() : $to;
        if (OpenFor::long($draft->ir)) {  // trades of weeks finish one by one; the search begins one on every day (Sentinel search.chains)
            $priced = array_values(array_diff(SearchReport::weekdays(['from' => $priced[0], 'to' => $to->toDateString()]), array_keys($missed)));
        }
        $used = $before->max('exam_to')?->toDateString();
        $from = $used !== null && $used >= $sealed->toDateString() ? CarbonImmutable::parse($used, 'Asia/Kolkata')->addDay() : $sealed;
        $from = $from->isWeekend() ? $from->nextWeekday() : $from;
        $end = $cut->subDay()->isWeekend() ? $cut->subDay()->previousWeekday() : $cut->subDay();
        $fresh = $from->lte($end) ? $from->diffInWeekdays($end->addDay()) : 0;

        return ['from' => $priced[0], 'to' => $to->toDateString(), 'list' => $priced, 'priced' => count($priced),
            'missed' => count(array_filter(array_keys($missed), fn ($d) => $d > $priced[0])),
            'exam' => $fresh >= $c['checks']['exam_days'] ? ['from' => $from->toDateString(), 'to' => $end->toDateString()] : null, 'exam_used' => $used];
    }

    /**
     * The rules of this strategy that sat a final exam and failed it: a later search must not bring them back.
     *
     * @return list<array{ir: array<string, mixed>, search: int, net: float, base: float, version: int, from: string, to: string}>
     */
    public static function failed(LabRuleDraft $draft, ?int $beforeSearch = null): array
    {
        $out = [];
        $rows = StrategySearch::with('version')->whereHas('version', fn ($q) => $q->where('strategy_id', $draft->version->strategy_id))->whereNotNull('exam_from')
            ->where('market', $draft->ir['market'] ?? '')->when($beforeSearch, fn ($q) => $q->where('id', '<', $beforeSearch))->orderBy('id')->get();
        foreach ($rows as $s) {
            foreach ($s->result['exam']['tries'] ?? [] as [$i, $net, $ok]) {
                if (! $ok) {
                    $out[] = ['ir' => SearchSpace::rule($s->plan['ir'], $s->plan['settings'], array_column($s->result['tests'][$i]['c'], 1, 0)), 'search' => $s->id, 'net' => $net,
                        'base' => $s->result['exam']['base'], 'version' => $s->version->version_number, 'from' => $s->exam_from->toDateString(), 'to' => $s->exam_to->toDateString()];
                }
            }
        }

        return $out;
    }

    /** The exam this very rule failed, or null. @param array<string, mixed>|null $ir another rule of the strategy */
    public static function failedExam(LabRuleDraft $draft, ?array $ir = null, ?int $beforeSearch = null): ?array
    {
        $ir ??= $draft->ir;

        return collect(self::failed($draft, $beforeSearch))->first(fn ($f) => app(RuleChanges::class)->between($f['ir'], $ir) === []);
    }

    /** The searches that led to this version: v3, 344 tests, v5. */
    private static function path(LabRuleDraft $draft, Collection $before): array
    {
        $out = [];
        $at = $draft->strategy_version_id;
        while (($s = $before->firstWhere('saved_version_id', $at)) && count($out) < 9) {
            array_unshift($out, ['from' => $s->version->version_number, 'tests' => $s->tests, 'to' => $s->savedVersion?->version_number]);
            $at = $s->strategy_version_id;
        }

        return $out;
    }
}
