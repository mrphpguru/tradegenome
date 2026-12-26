<?php

namespace App\Domain\PublicLab\Support;

use App\Domain\PublicLab\Actions\QueueChangeChecks;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Support\RuleEngine;
use App\Domain\Strategy\Support\TestRunTrades;
use App\Domain\Strategy\Support\VersionComparison;
use App\Domain\StrategyCompiler\Blocks\IrRenderer;
use App\Domain\StrategyCompiler\Blocks\RuleChanges;
use Illuminate\Support\Collection;

/**
 * "One strategy, all its versions" (mockup 128, owner 26 Dec 2026): what the top of a strategy's screen shows for the
 * version that is open. Read only.
 */
final class VersionScreen
{
    public function __construct(private readonly RuleChanges $changes, private readonly IrRenderer $renderer)
    {
    }

    /** @return ?array<string, mixed> null while the strategy has one version */
    public function of(LabRuleDraft $draft): ?array
    {
        $family = StrategyFamily::of($draft);
        if ($family->count() < 2) {
            return null;
        }
        $draft = $family->firstWhere('strategy_version_id', $draft->strategy_version_id);
        $runs = StrategyFamily::runs($family);
        $cmp = StrategyFamily::compare($family, $runs);
        $n = $draft->version->version_number;
        $base = StrategyFamily::base($draft, $family);
        $b = $base?->version->version_number;
        $changes = $base ? $this->changes->between($base->ir, $draft->ir) : [];
        $tested = $family->filter(fn ($d) => $runs->get($d->strategy_version_id)?->status === TestRunStatus::Done);

        return [
            'n' => $n,
            'versions' => $family->map(fn ($d) => ['id' => $d->id, 'n' => $k = $d->version->version_number, 'net' => $cmp['versions'][$k]['net'] ?? null,
                'says' => isset($cmp['versions'][$k]) ? VersionComparison::tag($cmp, $k) : self::state($runs->get($d->strategy_version_id))])->all(),
            'compare' => $cmp,
            'verdict' => match (true) {
                $cmp !== null => VersionComparison::verdict($cmp),
                $tested->count() < 2 => $tested->count() === 1 ? 'Only version '.$tested->first()->version->version_number.' has a finished backtest. Test another version to compare them.' : 'No version has a finished backtest yet.',
                default => 'These versions have no tested days in common, or count in different money, so they can’t be compared.',
            },
            'this' => $cmp['versions'][$n] ?? null,
            'base' => $b,
            'before' => $b === null ? null : ($cmp['versions'][$b] ?? null),
            'state' => self::state($runs->get($draft->strategy_version_id)),
            'changes' => array_map(fn ($c) => array_diff_key($c, ['ir' => 1]), $changes),
            'does' => $base ? [] : $this->does($draft->ir),
            'effects' => $base && isset($cmp['versions'][$n], $cmp['versions'][$b]) ? $this->effects($draft, $base, $changes, $runs, $tested) : null,
        ];
    }

    private static function state(?StrategyTestRun $run): string
    {
        return match ($run?->status) {
            null => 'not tested',
            TestRunStatus::Done => 'tested',
            TestRunStatus::Failed => 'test failed',
            default => 'testing now',
        };
    }

    /** @return list<array{label: string, text: string}> the first version in the words of the builder */
    private function does(array $ir): array
    {
        $end = $this->renderer->ending($ir);

        return array_values(array_filter([
            ['label' => 'Start', 'text' => $this->renderer->trigger($ir, true)['start']],
            ['label' => 'End', 'text' => $end['close']],
            ['label' => 'While it is open', 'text' => implode(' ', $end['open'])],
        ], fn ($l) => $l['text'] !== ''));
    }

    /**
     * What each change did on its own, from its checks: [label, what it added to the version before]; null when there is
     * nothing to measure (one change, or changes that can't be tested alone).
     *
     * @return ?array{rows: list<array{label: string, net: ?float}>, done: int, all: int, ask: bool}
     */
    private function effects(LabRuleDraft $draft, LabRuleDraft $base, array $changes, Collection $runs, Collection $tested): ?array
    {
        $each = QueueChangeChecks::measurable($changes);
        if ($each === []) {
            return null;
        }
        $checks = StrategyTestRun::withChanges()->with('version')->where('strategy_version_id', $draft->strategy_version_id)->where('kind', StrategyTestRun::CHANGE)
            ->orderBy('id')->get(['id', 'strategy_version_id', 'market', 'kind', 'status', 'change', 'updated_at'])
            ->filter(fn ($r) => QueueChangeChecks::current($r, $base->strategy_version_id));
        $done = $checks->where('status', TestRunStatus::Done);
        $failed = $checks->where('status', TestRunStatus::Failed)->isNotEmpty();
        $wait = $checks->isNotEmpty() && ! $failed && $done->count() < $checks->count();
        $ask = ($checks->isEmpty() || $failed) && ! RuleEngine::outdated($runs[$base->strategy_version_id]->fresh());
        $rows = [];
        if (! $wait && $done->isNotEmpty()) {
            $days = $tested->map(fn ($d) => TestRunTrades::byDay($runs[$d->strategy_version_id], $d->ir))->values()->all();
            $from = TestRunTrades::byDay($runs[$base->strategy_version_id], $base->ir);
            $rows = $done->map(fn ($r) => ['label' => ($r->change['new'] ?? '') === 'none' ? 'No '.lcfirst($r->change['label']) : $r->change['label'].' '.$r->change['new'],
                'net' => VersionComparison::effect($from, TestRunTrades::byDay($r, $base->ir), $days)])->values()->all();
        }

        return $rows === [] && ! $wait && ! $ask ? null : ['rows' => $rows, 'done' => $done->count(), 'all' => $wait ? $checks->count() : count($each), 'ask' => $ask, 'wait' => $wait];
    }

    /**
     * Where each version's name stands at the end of its line, in % of the chart's height, moved apart so they never cover
     * each other; with many versions only the open, the best, the worst and the newest are named.
     *
     * @return array{lines: array<int, string>, zero: float, names: array<int, float>}
     */
    public static function chart(array $cmp, int $open): array
    {
        $all = array_merge([0.0], ...array_column($cmp['versions'], 'line'));
        [$lo, $hi] = [min($all), max($all)];
        $y = fn (float $v) => round(4 + 92 * ($hi - $v) / max($hi - $lo, 1e-9), 2);
        $lines = array_map(function ($v) use ($y) {
            $dx = 100 / max(1, count($v['line']) - 1);

            return implode('', array_map(fn ($p, $i) => ($i ? 'L' : 'M').round($i * $dx, 2).' '.$y($p), $v['line'], array_keys($v['line'])));
        }, $cmp['versions']);
        $named = array_keys($cmp['versions']);
        if (count($named) > 6) {
            $named = array_unique([$open, $cmp['best'][0], $cmp['worst'], end($named)]);
        }
        $names = [];
        foreach ($named as $n) {
            if (isset($cmp['versions'][$n])) {
                $names[$n] = $y(end($cmp['versions'][$n]['line']));
            }
        }
        asort($names);
        $gap = 9.0;
        $prev = -$gap;
        foreach ($names as $n => $at) {
            $names[$n] = $prev = max($at, $prev + $gap);
        }
        $next = 98.0 + $gap;
        foreach (array_reverse($names, true) as $n => $at) {
            $names[$n] = $next = min($at, $next - $gap);
        }

        return ['lines' => $lines, 'zero' => $y(0.0), 'names' => $names];
    }
}
