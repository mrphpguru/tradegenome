<?php

namespace App\Domain\Strategy\Actions;

use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyTestRun;
use InvalidArgumentException;

/** Sentinel's side of a "Test now" run (mockup 115), called through `strategy:test-runs`: start, finish or fail. */
final class RecordTestRun
{
    public function start(StrategyTestRun $run): void
    {
        $this->expect($run, [TestRunStatus::Queued]);
        $run->update(['status' => TestRunStatus::Running, 'started_at' => now()]);
    }

    /** @param array<string, mixed> $result the bench's summary (contract in docs/strategy-builder/SB-3 §4c) */
    public function finish(StrategyTestRun $run, array $result): void
    {
        $this->expect($run, [TestRunStatus::Queued, TestRunStatus::Running]);
        foreach (['trades', 'net_r'] as $k) {
            if (! array_key_exists($k, $result)) {
                throw new InvalidArgumentException("The result has no {$k}.");
            }
        }
        if (! $run->isOfficial()) {
            $result['verdict'] = null;
        }
        if ($run->kind === StrategyTestRun::CHANGE) {  // only what the comparison reads
            $result['trade_list'] = array_map(fn ($t) => array_intersect_key($t, array_flip(['entry_ms', 'net_inr', 'r', 'position_exit', 'exit_kind'])), $result['trade_list'] ?? []);
        }
        $run->update(['status' => TestRunStatus::Done, 'result' => $result, 'error' => null,
            'started_at' => $run->started_at ?? now(), 'finished_at' => now()]);
    }

    public function fail(StrategyTestRun $run, string $error): void
    {
        $this->expect($run, [TestRunStatus::Queued, TestRunStatus::Running]);
        $run->update(['status' => TestRunStatus::Failed, 'error' => mb_substr($error, 0, 2000), 'finished_at' => now()]);
    }

    /**
     * Runs left 'running' longer than $minutes are failed with a plain reason (22 Dec 2026: run 15 was killed for memory
     * and stayed 'running'). Sentinel's job stops a child at 30 minutes, so a longer run has no process behind it.
     *
     * @return list<int> the failed run ids
     */
    public function failStale(int $minutes): array
    {
        $ids = [];
        StrategyTestRun::withChanges()->where('status', TestRunStatus::Running->value)->where('started_at', '<', now()->subMinutes($minutes))
            ->get()->each(function (StrategyTestRun $run) use ($minutes, &$ids) {
                $this->fail($run, "Stopped: no result after {$minutes} minutes (the test process ended or was stopped). Press the test again to retry.");
                $ids[] = $run->id;
            });

        return $ids;
    }

    /** @param list<TestRunStatus> $from */
    private function expect(StrategyTestRun $run, array $from): void
    {
        if (! in_array($run->status, $from, true)) {
            throw new InvalidArgumentException('Run #'.$run->id.' is '.$run->status->value.'.');
        }
    }
}
