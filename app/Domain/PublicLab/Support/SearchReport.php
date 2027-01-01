<?php

namespace App\Domain\PublicLab\Support;

use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Enums\SearchStatus;
use App\Domain\Strategy\Models\StrategySearch;
use App\Domain\Strategy\Support\VersionComparison;
use App\Domain\StrategyCompiler\Blocks\SearchSpace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** What "Find a better version" (mockup 129) shows before, while and after a search, in words and as the map's data. Read only. */
final class SearchReport
{
    public const GROUPS = ['settings' => 'Settings', 'trade' => 'The trade itself'];

    /** The map before a search: the versions on the learning days. */
    public function before(LabRuleDraft $draft, array $desk): array
    {
        return ['phase' => 'before', 'base' => $draft->version->version_number, 'versions' => SearchDesk::versions($draft, $desk['days']['list']), 'tests' => []];
    }

    public function running(LabRuleDraft $draft, StrategySearch $s): array
    {
        $now = $s->progress();
        $plan = $now['plan'] ?? SearchDesk::count($s->plan['settings'], array_column($s->plan['settings'], 'chosen', 'id'), $s->plan['rounds'] ?? null);
        $batch = $now['now'] ?? [];
        $done = (int) ($now['done'] ?? 0) + (int) floor(($now['share'] ?? 0) * count($batch) * (($now['phase'] ?? '') === 'learn' ? 1 : 0));

        return ['plan' => $plan, 'total' => max($done, array_sum($plan)), 'tested' => $done, 'round' => $now['round'] ?? 1, 'step' => $s->status === SearchStatus::Queued ? 'queued' : ($now['phase'] ?? 'base'),
            'day' => isset($now['day']) ? VersionComparison::day($now['day'], 'j M Y') : null, 'dates' => self::dates($s->plan['learn']['from'], $s->plan['learn']['to'], null, null, $s->plan['exam'], false),
            'wait' => self::wait($now, $s->status === SearchStatus::Queued ? 'queued' : ($now['phase'] ?? 'base'), $done, max($done, array_sum($plan))), 'since' => $s->started_at,
            'map' => ['phase' => 'run', 'base' => $draft->version->version_number, 'versions' => Cache::remember("strategy-search-versions-{$s->id}", 3600, fn () => SearchDesk::versions($draft, self::weekdays($s->plan['learn']))),  // the page asks every 2 s
                'tests' => array_map(fn ($t) => ['f' => $t[0], 'n' => $t[1]], $now['dots'] ?? []),
                'now' => array_map(fn ($c) => ['words' => self::words(array_map(fn ($k) => [$k, $c[$k]], array_keys($c)), $s->plan['settings']) ?: 'as it is', 'set' => (object) $c], $batch)]];
    }

    /**
     * What the waiting screen draws (components/tg/wait): first the version's own days, then every finished test, each by its result.
     *
     * @return array{share: ?int, draw: array<string, mixed>}
     */
    private static function wait(array $now, string $step, int $done, int $total): array
    {
        $tests = $now['dots'] ?? [];
        $rows = $tests !== [] ? array_map(fn ($t) => ['Its result: '.RuleDraftList::money((float) $t[1], '₹'), $t[1]], $tests)
            : array_map(fn ($t) => [VersionComparison::day($t[0], 'j M Y'), $t[1]], $now['trades'] ?? []);
        $each = max(1, (int) ceil(count($rows) / 240));
        $share = match ($step) { 'base', 'exam' => (float) ($now['share'] ?? 0), 'learn' => $total > 0 ? $done / $total : 0.0, default => null };

        return ['share' => $share === null ? null : (int) floor(100 * min(1, $share)),
            'draw' => ['key' => $tests !== [] ? 'tests' : 'days', 'unit' => $tests !== [] ? '' : 'days', 'n' => count($rows), 'each' => $each,
                'phase' => match ($step) { 'queued' => 'queued', 'check', 'exam' => 'checking', default => $rows === [] ? 'reading' : 'trades' },
                'trades' => array_map(fn ($c) => [end($c)[0], array_sum(array_column($c, 1))], array_chunk($rows, $each))]];
    }

    /** @return array<string, mixed> */
    public function done(LabRuleDraft $draft, StrategySearch $s): array
    {
        [$r, $base] = [$s->result, $draft->version->version_number];
        $sets = collect($s->plan['settings'])->keyBy('id');
        $combo = fn (array $c) => self::words(array_map(fn ($x) => [$x[0], $sets[$x[0]]['values'][$x[1]]['label']], $c), $s->plan['settings']);
        $end = $r['winner'] !== null;
        $next = $s->savedVersion?->version_number ?? ($draft->version->strategy->versions()->max('version_number') + 1);
        $best = $r['tests'][$r['best']];
        $alive = array_map(fn ($k) => count(array_filter($r['tests'], fn ($t) => $t['k'] > $k)), range(0, 4));
        $examined = $r['exam'] !== null;
        $names = fn (array $ids) => array_map(fn ($k) => lcfirst($sets[$k]['long']), $ids);
        $tests = array_map(fn ($t) => ['f' => $t['f'], 'n' => $t['n'], 'k' => $t['k'], 'o' => $t['w'] !== 'failed' && $t['k'] < 5 ? $t['k'] : 0, 'c' => $combo($t['c']), 'w' => self::why($t, $r, $base, $next)], $r['tests']);

        $all = StrategySearch::where('strategy_version_id', $s->strategy_version_id)->where('market', $s->market)->where('status', SearchStatus::Done)->pluck('tests');

        return ['tries' => ['searches' => $all->count(), 'tests' => (int) $all->sum(), 'earned' => count(array_filter($r['tests'], fn ($t) => $t['n'] > 0)),
            'changed' => array_map(fn ($x) => [$sets[$x[0]]['name'], $sets[$x[0]]['now'], $sets[$x[0]]['values'][$x[1]]['label']], $best['c'])],
            'r' => $r, 'end' => $end, 'next' => $next, 'best' => $best, 'changes' => $combo($best['c']), 'alive' => $alive, 'examined' => $examined,
            'failed' => $end && ! $examined ? SearchDesk::failedExam($draft, SearchSpace::rule($s->plan['ir'], $s->plan['settings'], $s->winner()), $s->id) : null,
            'own' => $r['own'] ?? null, 'saved' => $s->savedVersion ? LabRuleDraft::where('strategy_version_id', $s->saved_version_id)->whereNull('archived_at')->value('id') : null,
            'levels' => $examined ? 4 : ($end ? 3 : 4), 'tried' => count($tests), 'flat' => $names($r['flat']),
            'lanes' => array_map(fn ($l) => $l + ['long' => $sets[$l['id']]['long'], 'now' => $sets[$l['id']]['now'], 'labels' => array_column($sets[$l['id']]['values'], 'label'),
                'at' => array_column($best['c'], 1, 0)[$l['id']]], $r['lines']),
            'room' => $this->room($draft, $s), 'dates' => self::dates($r['days']['from'], $r['days']['to'], count($r['days']['used']), $r['days']['without_price'], $r['exam'] ?? $s->plan['exam'], $examined),
            'map' => ['phase' => 'done', 'id' => $s->id, 'base' => $base, 'next' => $next, 'end' => $end, 'best' => $r['best'], 'levels' => $examined ? 4 : 3,
                'versions' => [['n' => $base] + $r['base'], ...array_values(array_filter(isset($r['held']) ? [] : SearchDesk::versions($draft, $r['days']['used']), fn ($v) => $v['n'] !== $base && $v['n'] !== $s->savedVersion?->version_number))], 'tests' => $tests]];
    }

    /**
     * The tested dates, for every screen (owner 26 Dec 2026: "it does not have the date range of data tested").
     *
     * @return array{learn: string, days: ?int, missed: ?int, exam: ?string, seen: bool}
     */
    public static function dates(string $from, string $to, ?int $days, ?int $missed, ?array $exam, bool $seen): array
    {
        return ['learn' => self::range($from, $to), 'days' => $days, 'missed' => $missed, 'exam' => $exam ? self::range($exam['from'], $exam['to']) : null, 'seen' => $seen];
    }

    /** What is still open: nothing of it tried yet, some, or all. */
    private function room(LabRuleDraft $draft, StrategySearch $s): array
    {
        $tried = [];
        for ($x = $s; $x; $x = StrategySearch::where('saved_version_id', $x->strategy_version_id)->where('status', SearchStatus::Done)->latest('id')->first()) {
            foreach ($x->plan['settings'] as $k) {
                if ($k['chosen'] !== []) {
                    $tried[$k['group']][$k['id']] = true;
                }
            }
        }
        $out = [];
        foreach (self::GROUPS as $g => $name) {
            $all = collect($s->plan['settings'])->where('group', $g)->count();
            $n = count($tried[$g] ?? []);
            if ($all) {
                $out[] = ['name' => $name, 'left' => (int) round(100 * (1 - 0.88 * $n / $all)), 'says' => match (true) {
                    $n === 0 => 'not tried yet', $n < $all => 'partly tried', default => 'little left',
                }];
            }
        }

        return $out;
    }

    private static function why(array $t, array $r, int $base, int $next): string
    {
        return match ($t['w']) {
            'better' => $t['n'] > $r['base']['net'] && $t['f'] >= $r['base']['fall'] ? "Its worst fall was not smaller than version {$base}’s."
                : ($t['n'] > $r['base']['net'] ? "Not clearly better than version {$base}." : "Version {$base} earned more."),
            'prices' => 'Too many days had no option prices for it.',
            'few' => 'Too few trades to tell skill from luck.',
            'random' => 'Not clearly better than random entries with the same stop and target.',
            'luck' => 'The same search on prices with no edge in them found a try as good, so it is luck.',
            'near' => 'Its neighbours lose money, so it was luck.',
            'unlooked' => 'Others did better, so its neighbours were not all tested.',
            'months' => 'It did not earn in most months.',
            'expiries' => 'It did not earn on most expiries.',
            'big' => 'It loses on big-move days.',
            'calm' => 'It loses on calm days.',
            'failed' => 'The same settings already sat the final exam and did not pass.',
            'exam' => 'It failed the final exam.',
            'later' => 'It passed three checks, but only the best three take the exam.',
            'also' => "It passed too, but version {$next} ranks higher.",
            default => 'Passed every check.',
        };
    }

    /** "Start 09:40, leg stop 35%" from [[setting id, value in words], …]. */
    private static function words(array $c, array $settings): string
    {
        $names = array_column($settings, 'name', 'id');

        return Str::ucfirst(implode(', ', array_map(fn ($x) => lcfirst($names[$x[0]]).' '.$x[1], $c)));
    }

    public static function range(string $from, string $to): string
    {
        return VersionComparison::day($from, substr($from, 0, 4) === substr($to, 0, 4) ? 'j M' : 'j M Y').' to '.VersionComparison::day($to, 'j M Y');
    }

    public static function weekdays(array $learn): array
    {
        $out = [];
        for ($d = CarbonImmutable::parse($learn['from']); $d->toDateString() <= $learn['to']; $d = $d->addWeekday()) {
            $out[] = $d->toDateString();
        }

        return $out;
    }
}
