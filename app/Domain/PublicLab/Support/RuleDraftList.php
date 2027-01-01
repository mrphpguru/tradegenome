<?php

namespace App\Domain\PublicLab\Support;

use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Actions\QueueTestRun;
use App\Domain\Strategy\Enums\StrategyStage;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyStageChange;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Support\BacktestNumbers;
use App\Domain\Strategy\Support\LiveGate;
use App\Domain\Strategy\Support\PaperRecord;
use App\Domain\Strategy\Support\TestRunTrades;
use App\Domain\Strategy\Support\VersionComparison;
use App\Domain\StrategyCompiler\Blocks\IrRenderer;
use App\Domain\StrategyCompiler\Blocks\PerpRules;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Every strategy as one list row (mockups 123 and 128, owner 26 Dec 2026), its versions together and an undecided draft on its own: where it stands, its official backtest in the unit
 * the builder shows (money when the rule has a size, else R) and the one next step. Read only. A finished run never
 * changes, so its headline numbers are kept by run id and its trade list is read once.
 */
final class RuleDraftList
{
    public const GROUPS = ['need' => 'Needs you', 'todo' => 'To backtest', 'run' => 'Testing', 'done' => 'Tested', 'paper' => 'On paper', 'no' => 'Not testable', 'arch' => 'Archived'];

    public const SORTS = ['date' => 'Last worked on first', 'need' => 'Needs you first', 'best' => 'Best result first', 'name' => 'Name A to Z'];

    private const ORDER = ['need', 'todo', 'run', 'paper', 'done', 'no', 'arch'];

    public function __construct(private readonly IrRenderer $renderer)
    {
    }

    /** @return Collection<int, array<string, mixed>> newest first */
    public function rows(): Collection
    {
        $drafts = LabRuleDraft::query()->latest('id')
            ->get(['id', 'request_id', 'summary', 'ir', 'errors', 'not_fitting', 'status', 'strategy_version_id', 'archived_at', 'created_at', 'updated_at']);
        $versions = $drafts->pluck('strategy_version_id')->filter()->unique()->values();
        $runs = StrategyTestRun::query()->whereIn('strategy_version_id', $versions)->latest('id')
            ->get(['id', 'strategy_version_id', 'market', 'kind', 'status', 'created_at', 'finished_at', 'updated_at'])->groupBy('strategy_version_id');
        $stages = StrategyStageChange::query()->whereIn('strategy_version_id', $versions)->orderBy('id')
            ->get(['id', 'strategy_version_id', 'market', 'stage', 'created_at'])->groupBy('strategy_version_id');

        $numbers = StrategyVersion::query()->whereIn('id', $versions)->get(['id', 'strategy_id', 'version_number'])->keyBy('id');
        $of = fn (LabRuleDraft $d) => ($numbers[$d->strategy_version_id]->strategy_id ?? '').'|'.($d->ir['market'] ?? '');
        $sizes = $drafts->whereNotNull('strategy_version_id')->groupBy($of)->map(fn ($g) => $g->unique('strategy_version_id')->count());

        return $drafts->map(function (LabRuleDraft $d) use ($runs, $stages, $numbers, $of, $sizes) {
            $n = $numbers[$d->strategy_version_id]->version_number ?? null;
            $row = $this->row($d, $runs->get($d->strategy_version_id, collect()), $stages->get($d->strategy_version_id, collect()));
            if ($row['group'] === 'arch' && $n !== null && $sizes[$of($d)] > 1) {
                $row['stage'] = 'Archived, version '.$n;
            }

            return $row + ['ids' => [$d->id], 'n' => $n, 'ir' => $d->ir, 'versions' => 1,
                'family' => $d->status === LabDraftStatus::Approved && $d->archived_at === null && $n !== null ? $of($d) : 'draft '.$d->id];
        })->groupBy('family')->map(fn (Collection $g) => $this->family($g))->values();
    }

    /**
     * The versions of one strategy as one row (mockup 128): it opens on the newest one and shows the result of the version
     * that makes most or loses least on the days all of them were tested.
     *
     * @param  Collection<int, array<string, mixed>>  $rows  newest first
     */
    private function family(Collection $rows): array
    {
        $all = $rows->pluck('ids')->flatten()->all();
        $rows = $rows->unique('n')->sortByDesc('n')->values();
        $new = $rows->first();
        if ($rows->count() < 2) {
            return ['ids' => $all, 'ir' => null] + $new;
        }
        $done = $rows->whereNotNull('run_id')->sortBy('n');
        $cmp = VersionComparison::of($done->map(fn ($r) => ['n' => $r['n'], 'run' => $r['run'], 'ir' => $r['ir']])->values()->all());
        $nets = $cmp ? array_map(fn ($v) => $v['net'], $cmp['versions']) : [];
        $best = $cmp ? $done->firstWhere('n', array_search(max($nets), $nets, true)) : $done->last();
        $paper = $rows->firstWhere('group', 'paper');
        $busy = $rows->firstWhere('group', 'run');
        $count = $rows->count().' versions';

        return [
            'ids' => $all, 'ir' => null, 'run' => null, 'versions' => $rows->count(),
            'group' => $paper ? 'paper' : ($busy ? 'run' : $new['group']),
            'stage' => match (true) {
                $paper !== null => $count.', version '.$paper['n'].' '.lcfirst($paper['stage']),
                $busy !== null => $count.', testing version '.$busy['n'],
                $new['group'] === 'done' => $count.', newest tested '.lcfirst(self::day($new['updated'])),
                default => $count.', newest '.lcfirst($new['stage']),
            },
            'run_id' => $best['run_id'] ?? null,
            'paper_run' => $paper['paper_run'] ?? null,
            'result' => $best === null ? null : ($cmp ? ['net' => $nets[$best['n']], 'unit' => $cmp['unit'],
                'says' => 'version '.$best['n'].($nets[$best['n']] > 0 ? ' makes most' : ' loses least')] : ['says' => 'version '.$best['n']]) + $best['result'],
            'updated' => $this->newest($rows->pluck('updated')->all()),
            'find' => $rows->pluck('find')->implode(' '),
        ] + $new;
    }

    private static function day(?CarbonInterface $at): string
    {
        return self::when($at) === 'Today' ? 'today' : 'on '.$at?->copy()->timezone('Asia/Kolkata')->format('j M');
    }

    /** @param  Collection<int, array<string, mixed>>  $rows */
    public static function filter(Collection $rows, string $search, string $market): Collection
    {
        $words = preg_split('/\s+/', mb_strtolower(trim($search)), -1, PREG_SPLIT_NO_EMPTY);

        return $rows->filter(fn ($r) => ($market === '' || $r['market_id'] === $market)
            && collect($words)->every(fn ($w) => str_contains($r['find'], $w)))->values();
    }

    /** @param  Collection<int, array<string, mixed>>  $rows */
    public static function sort(Collection $rows, string $by): Collection
    {
        $new = fn ($a, $b) => $b['id'] <=> $a['id'];

        return $rows->sort(match ($by) {
            'date' => fn ($a, $b) => $b['updated'] <=> $a['updated'] ?: $new($a, $b),
            'name' => fn ($a, $b) => strnatcasecmp($a['name'], $b['name']) ?: $new($a, $b),
            // rupees, dollars and R can't be compared: winners first, then each unit by its own size
            'best' => fn ($a, $b) => self::best($a) <=> self::best($b) ?: $new($a, $b),
            default => fn ($a, $b) => array_search($a['group'], self::ORDER, true) <=> array_search($b['group'], self::ORDER, true) ?: $new($a, $b),
        })->values();
    }

    /** @return array{0: int, 1: int, 2: float} smallest = best */
    private static function best(array $row): array
    {
        $net = $row['result']['net'] ?? null;
        if ($net === null) {
            return [2, 0, 0.0];
        }

        return [$net > 0 ? 0 : 1, match ($row['result']['unit']) { '₹' => 0, 'R' => 2, default => 1 }, -$net];
    }

    /**
     * The headline of a finished run: net after costs in its unit, trades, % won and the costs in it (null = not known).
     *
     * @return array{net: ?float, unit: string, trades: int, won: ?int, costs: ?float}
     */
    public static function result(StrategyTestRun $run, ?array $ir): array
    {
        $money = is_array($ir['money'] ?? null) ? $ir['money'] : null;

        $hide = \App\Domain\PublicLab\Support\ExamWindow::hides($run) ? \App\Domain\PublicLab\Support\ExamWindow::window()['from'] : '';  // split-guard-1

        return Cache::remember('rule-draft-result:1:'.$run->id.':'.$run->updated_at?->timestamp.':'.md5(json_encode([$money, $ir['tz'] ?? null, $hide])), now()->addDays(30), function () use ($run, $ir, $money) {
            $full = $run->relationLoaded('version') || array_key_exists('result', $run->getAttributes()) ? $run : StrategyTestRun::with('version')->find($run->id);
            $res = TestRunTrades::masked($full, $full->result ?? []);
            if (isset($res['money'])) {
                $m = $res['money'];
                $n = (int) ($m['trades'] ?? 0);

                return ['net' => (float) ($m['net_inr'] ?? 0), 'unit' => '₹', 'trades' => $n, 'won' => $n ? (int) round(100 * ($m['wins'] ?? 0) / $n) : null,
                    'costs' => isset($m['charges_inr']) ? (float) $m['charges_inr'] : null];
            }
            if ($money !== null && PerpRules::errors($money) === []
                && ($b = BacktestNumbers::of(TestRunTrades::rows($full), $res, $money, $run->market, (string) ($ir['tz'] ?? 'UTC'))) !== null) {
                return ['net' => (float) $b['net'], 'unit' => $b['symbol'], 'trades' => $b['trades'], 'won' => (int) $b['win_pct'], 'costs' => (float) $b['costs']];
            }

            return ['net' => isset($res['net_r']) ? (float) $res['net_r'] : null, 'unit' => 'R', 'trades' => (int) ($res['trades'] ?? 0),
                'won' => isset($res['win_pct']) ? (int) round((float) $res['win_pct']) : null, 'costs' => null];
        });
    }

    /**
     * The profit line of a finished run as an SVG path in a 72 × 30 box, and where zero lies in it: the running total of
     * its trades in money after costs (R for a chart rule), in at most 36 points. Kept by run id like the headline.
     *
     * @return ?array{path: string, zero: float}
     */
    public static function line(int $runId): ?array
    {
        $line = Cache::remember('rule-draft-line:1:'.$runId, now()->addDays(30), function () use ($runId) {
            $run = StrategyTestRun::find($runId);
            $nets = $run ? array_map(fn ($t) => (float) ($t['net_inr'] ?? $t['r']), TestRunTrades::raw($run)) : [];
            if (count($nets) < 2) {
                return ['path' => ''];
            }
            $sum = [0.0];
            foreach (array_chunk($nets, (int) ceil(count($nets) / 36)) as $part) {
                $sum[] = end($sum) + array_sum($part);
            }
            [$lo, $hi] = [min($sum), max($sum)];
            $y = fn (float $v) => round(28 - 26 * ($v - $lo) / max($hi - $lo, 1e-9), 1);
            $dx = 72 / (count($sum) - 1);

            return ['path' => implode('', array_map(fn ($v, $i) => ($i ? 'L' : 'M').round($i * $dx, 1).' '.$y($v), $sum, array_keys($sum))), 'zero' => $y(0.0)];
        });

        return $line['path'] === '' ? null : $line;
    }

    /** "Today", "This week" or "Earlier", in IST: the headings of the list in its own order. */
    public static function when(?CarbonInterface $at): string
    {
        $day = $at?->copy()->timezone('Asia/Kolkata')->startOfDay();
        $today = now('Asia/Kolkata')->startOfDay();

        return match (true) {
            $day === null => 'Earlier',
            $day >= $today => 'Today',
            $day >= $today->subDays(6) => 'This week',
            default => 'Earlier',
        };
    }

    /** "+₹14,915", "−7.7 R"; the sign is a real minus. */
    public static function money(?float $v, string $unit, bool $signed = true): string
    {
        if ($v === null) {
            return '—';
        }
        $sign = $signed ? ($v > 0 ? '+' : ($v < 0 ? '−' : '')) : '';

        return $unit === 'R' ? $sign.number_format(abs($v), 1).' R' : $sign.$unit.IrRenderer::inr(abs(round($v)));
    }

    public static function marketName(?string $id): string
    {
        return $id === null || $id === '' ? '—' : str_replace(' (private)', '', QueueTestRun::MARKETS[$id][0] ?? strtoupper($id));
    }

    /**
     * @param  Collection<int, StrategyTestRun>  $runs  newest first
     * @param  Collection<int, StrategyStageChange>  $stages  oldest first
     * @return array<string, mixed>
     */
    private function row(LabRuleDraft $d, Collection $runs, Collection $stages): array
    {
        $ir = $d->ir ?? [];
        $market = (string) ($ir['market'] ?? '');
        $official = $runs->where('kind', StrategyTestRun::OFFICIAL)->where('market', $market);
        $done = $official->firstWhere('status', TestRunStatus::Done);
        $busy = $runs->first(fn ($r) => in_array($r->status, [TestRunStatus::Queued, TestRunStatus::Running], true));
        $paper = $stages->groupBy('market')->map->last()->first(fn ($s) => $s->stage === StrategyStage::Paper);
        [$group, $stage, $step] = $this->stands($d, $market, $official->first(), $done, $busy, $paper);
        $rule = $this->rule($d);
        $name = trim((string) ($ir['name'] ?? '')) ?: 'Untitled';
        $marketName = self::marketName($market);

        return [
            'id' => $d->id, 'name' => $name, 'rule' => $rule, 'market_id' => $market, 'market' => $marketName, 'tf' => strtoupper((string) ($ir['tf'] ?? '')),
            'group' => $group, 'stage' => $stage, 'step' => $step,
            'can_test' => $group === 'todo' && isset(QueueTestRun::MARKETS[$market]),
            'run_id' => $done?->id,
            'run' => $done,
            // the test on the market it is on paper for: what the On paper list compares with (StageTrades::compare)
            'paper_run' => $paper ? $runs->first(fn ($r) => $r->kind === StrategyTestRun::OFFICIAL && $r->status === TestRunStatus::Done && $r->market === $paper->market)?->id : null,
            'result' => $done ? self::result($done, $ir) : null,
            'updated' => $this->newest([$d->updated_at, $runs->first()?->finished_at ?? $runs->first()?->created_at, $stages->last()?->created_at]),
            'find' => mb_strtolower($name.' '.$rule.' '.$marketName.' #'.$d->id),
        ];
    }

    /** @return array{0: string, 1: string, 2: int} group, plain words, steps done (draft, approved, backtest, paper) */
    private function stands(LabRuleDraft $d, string $market, ?StrategyTestRun $last, ?StrategyTestRun $done, ?StrategyTestRun $busy, ?StrategyStageChange $paper): array
    {
        if ($d->archived_at !== null) {
            return ['arch', 'Archived', $done ? 3 : ($d->status === LabDraftStatus::Approved ? 2 : 1)];
        }
        if ($d->status === LabDraftStatus::Rejected) {
            return ['no', 'Not testable', 1];
        }
        if ($d->status !== LabDraftStatus::Approved) {
            $fix = count($d->errors ?? []) + count($d->not_fitting ?? []);

            return ['need', $d->status === LabDraftStatus::NeedsPerson && $fix > 0 ? $fix.' '.Str::plural('thing', $fix).' to fix' : $d->status->label(), 1];
        }
        if ($paper) {
            $n = (int) (PaperRecord::read($paper->strategy_version_id, $paper->market)['summary']['trades'] ?? 0);

            return ['paper', 'On paper, '.$n.' of '.LiveGate::get()['min_paper_trades'].' trades', 4];
        }
        if ($busy) {
            return ['run', $busy->status === TestRunStatus::Running ? 'Backtest running' : 'Backtest waiting', 2];
        }
        if ($done) {
            return ['done', 'Tested', 3];
        }

        return ['todo', match (true) {
            ! isset(QueueTestRun::MARKETS[$market]) => 'No test data yet',
            $last?->status === TestRunStatus::Failed => 'Backtest failed',
            default => 'Ready to backtest',
        }, 2];
    }

    /** One plain line: how the trade starts; the AI's summary while the blocks don't check out. */
    private function rule(LabRuleDraft $d): string
    {
        if (is_array($d->ir) && ($d->errors ?? []) === []) {
            try {
                return trim($this->renderer->trigger($d->ir, true)['start']);
            } catch (\Throwable) {  // an old draft whose blocks the vocabulary no longer knows still needs its row
            }
        }

        return trim((string) $d->summary);
    }

    /** @param  list<?CarbonInterface>  $times */
    private function newest(array $times): ?CarbonInterface
    {
        return collect($times)->filter()->sortByDesc(fn ($t) => $t->getTimestamp())->first();
    }
}
