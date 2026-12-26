<?php

namespace App\Domain\Strategy\Support;

use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyTestRun;

/**
 * What the backtest waiting screen shows (mockup 127, owner 26 Dec 2026): the run's real progress as Sentinel's test
 * wrote it (publiclab/progress.py), or its trades once it is done. Never an estimate. Read only.
 */
final class TestRunProgress
{
    /** More trades than this are drawn several to a step, so the strand and a poll stay small. */
    private const STEPS = 240;

    /**
     * @return array{phase: string, share: ?int, day: ?string, draw: array{phase: string, n: int, each: int, trades: list<array{0: string, 1: float}>}}
     */
    public static function of(StrategyTestRun $run): array
    {
        $now = match ($run->status) {
            TestRunStatus::Queued => ['phase' => 'queued'],
            TestRunStatus::Done => ['phase' => 'done', 'trades' => array_map(fn ($t) => [$t['entry_ms'], $t['net_inr'] ?? $t['r'] ?? 0], TestRunTrades::raw($run))],
            default => self::read($run->id) + ['phase' => 'reading'],
        };
        $trades = array_values(array_filter(is_array($now['trades'] ?? null) ? $now['trades'] : [], fn ($t) => is_array($t) && count($t) === 2));
        $each = max(1, (int) ceil(count($trades) / self::STEPS));

        return [
            'phase' => $now['phase'],
            'share' => isset($now['share']) ? (int) round(100 * $now['share']) : null,
            'day' => BacktestNumbers::testDay($now['day_ms'] ?? null),
            'draw' => ['phase' => $now['phase'], 'n' => count($trades), 'each' => $each, 'trades' => array_map(
                fn ($step) => [BacktestNumbers::testDay(end($step)[0]), round(array_sum(array_column($step, 1)), 2)], array_chunk($trades, $each))],
        ];
    }

    /** When a queued run starts. Seconds only when nothing is ahead and it was just queued (TestRunWake), else the minute check. */
    public static function startsWhen(StrategyTestRun $run): string
    {
        $ahead = StrategyTestRun::where('id', '<', $run->id)->whereIn('status', [TestRunStatus::Queued->value, TestRunStatus::Running->value])->count();

        return match (true) {
            $ahead === 1 => 'One test is ahead of it. It starts when that one is done.',
            $ahead > 1 => $ahead.' tests are ahead of it. It starts when they are done.',
            $run->created_at?->gt(now()->subSeconds(20)) => 'It starts in a few seconds.',
            default => 'It starts within a minute or two.',
        };
    }

    public static function file(int $runId): string
    {
        return dirname(TestRunTrades::file($runId)).'/progress-'.$runId.'.json';
    }

    private static function read(int $runId): array
    {
        $file = self::file($runId);
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        return is_array($data) && in_array($data['phase'] ?? null, ['reading', 'trades', 'checking'], true) ? $data : [];
    }
}
