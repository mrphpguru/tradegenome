<?php

namespace App\Console\Commands;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Actions\QueueChangeChecks;
use App\Domain\Strategy\Actions\RecordTestRun;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Support\TestRunTrades;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * Sentinel's door to the owner's "Test now" queue (mockup 115); Sentinel never writes Laravel tables.
 *   due                 JSON list of queued runs, oldest first, with the rule's export file; single-change checks last
 *   start  <id>         mark a run as testing
 *   finish <id> <file>  store the bench summary (JSON file) and mark it done
 *   fail   <id> <why>   mark it failed with the reason
 *   stale  <minutes>    mark runs 'running' for longer than that failed (the test process died or was stopped)
 */
class StrategyTestRunsCommand extends Command
{
    protected $signature = 'strategy:test-runs {action : due|start|finish|fail|stale} {id? : run id (stale: minutes)} {arg? : result file or reason}';

    protected $description = 'Owner-queued strategy test runs for Sentinel\'s bench (mockup 115).';

    public function handle(RecordTestRun $record, QueueChangeChecks $checks): int
    {
        if ($this->argument('action') === 'due') {
            $this->line(json_encode(StrategyTestRun::withChanges()->with('version')->where('status', TestRunStatus::Queued->value)
                ->orderByRaw("case when kind = 'change' then 1 else 0 end")->orderBy('id')->limit(20)->get()->map(fn (StrategyTestRun $r) => [
                    'id' => $r->id,
                    'version_id' => $r->strategy_version_id,
                    'ir_key' => $r->version?->ir['key'] ?? null,
                    'ir_hash' => $r->version?->ir_hash,
                    'ir_file' => $r->kind === StrategyTestRun::CHANGE ? QueueChangeChecks::file($r->id) : DecideRuleDraft::exportPath($r->version),
                    'market' => $r->market,
                    'second_market' => $r->second_market,
                    'kind' => $r->kind,
                    'period' => $r->period,
                    'from' => $r->from_date?->toDateString(),
                    'to' => $r->to_date?->toDateString(),
                ])->all(), JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        if ($this->argument('action') === 'stale') {
            $this->line(json_encode(['failed' => $record->failStale(max(1, (int) $this->argument('id')))]));

            return self::SUCCESS;
        }
        $run = StrategyTestRun::withChanges()->find((int) $this->argument('id'));
        if (! $run) {
            // its strategy was deleted while the test ran: the result it just wrote goes too
            if ($this->argument('action') === 'finish' && $this->argument('arg') === TestRunTrades::file((int) $this->argument('id'))) {
                File::delete($this->argument('arg'));
            }
            $this->line(json_encode(['error' => 'no such run']));

            return self::FAILURE;
        }
        try {
            match ($this->argument('action')) {
                'start' => $record->start($run),
                'finish' => $record->finish($run, $this->readResult((string) $this->argument('arg'))),
                'fail' => $record->fail($run, (string) ($this->argument('arg') ?: 'failed')),
                default => throw new InvalidArgumentException('action must be due, start, finish or fail'),
            };
        } catch (InvalidArgumentException $e) {
            $this->line(json_encode(['run_id' => $run->id, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE));

            return self::FAILURE;
        }
        $this->after($run->refresh(), $checks);
        $this->line(json_encode(['run_id' => $run->id, 'status' => $run->status->value]));

        return self::SUCCESS;
    }

    /** A new version's result is in: its changes are measured one by one next (mockup 128). A check's own files are not kept. */
    private function after(StrategyTestRun $run, QueueChangeChecks $checks): void
    {
        if ($run->kind === StrategyTestRun::CHANGE) {
            if (! in_array($run->status, [TestRunStatus::Queued, TestRunStatus::Running], true)) {
                File::delete([QueueChangeChecks::file($run->id), TestRunTrades::file($run->id)]);
            }
        } elseif ($run->isOfficial() && $run->status === TestRunStatus::Done) {
            try {
                $checks($run->version, $run->market);
            } catch (\Throwable $e) {
                report($e);  // the test itself is saved; the page offers the checks again
            }
        }
    }

    private function readResult(string $file): array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($data)) {
            throw new InvalidArgumentException('Result file missing or not JSON: '.$file);
        }

        return $data;
    }
}
