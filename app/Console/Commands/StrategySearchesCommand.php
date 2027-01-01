<?php

namespace App\Console\Commands;

use App\Domain\PublicLab\Actions\StartSearch;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Support\SearchDesk;
use App\Domain\Strategy\Actions\RecordSearch;
use App\Domain\Strategy\Enums\SearchStatus;
use App\Domain\Strategy\Models\StrategySearch;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Sentinel's door to the "Find a better version" queue (mockup 129), like strategy:test-runs.
 *   plan <draft id> <file> writes the plan of a trial run: nothing is recorded and the hidden days stay hidden
 *   due | start <id> | finish <id> <file> | fail <id> <why> | stale <minutes>
 */
class StrategySearchesCommand extends Command
{
    protected $signature = 'strategy:searches {action : plan|due|start|finish|fail|stale} {id? : search id (stale: minutes, plan: draft id)} {arg? : result file or reason}';

    protected $description = 'Owner-queued searches for a better strategy version, for Sentinel (mockup 129).';

    public function handle(RecordSearch $record, SearchDesk $desk, StartSearch $start): int
    {
        [$action, $id, $arg] = [$this->argument('action'), (int) $this->argument('id'), (string) $this->argument('arg')];
        if ($action === 'due') {
            $this->line(json_encode(StrategySearch::where('status', SearchStatus::Queued)->orderBy('id')->limit(5)->get(['id'])
                ->map(fn ($s) => ['id' => $s->id, 'plan_file' => $s->planFile()])->all(), JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        if ($action === 'plan') {
            $draft = LabRuleDraft::with('version')->findOrFail($id);
            $plan = ['exam' => null] + $start->plan($draft, $desk->of($draft)['on'] ?? []);
            $this->line(json_encode(['plan_file' => $arg, 'bytes' => file_put_contents($arg, json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))], JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        if ($action === 'stale') {
            $this->line(json_encode(['failed' => $record->failStale(max(1, $id))]));

            return self::SUCCESS;
        }
        try {
            $s = StrategySearch::find($id) ?? throw new InvalidArgumentException('no such search');
            match ($action) {
                'start' => $record->start($s),
                'finish' => tap($record->finish($s, is_file($arg) ? (json_decode((string) file_get_contents($arg), true) ?? []) : []), fn () => \App\Domain\PublicLab\Support\ExamWindow::forget()),
                'fail' => $record->fail($s, $arg ?: 'failed'),
                default => throw new InvalidArgumentException('action must be plan, due, start, finish, fail or stale'),
            };
        } catch (InvalidArgumentException $e) {
            $this->line(json_encode(['id' => $id, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE));

            return self::FAILURE;
        }
        $this->line(json_encode(['id' => $s->id, 'status' => $s->status->value]));

        return self::SUCCESS;
    }
}
