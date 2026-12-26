<?php

namespace App\Domain\Strategy\Actions;

use App\Domain\Strategy\Enums\SearchStatus;
use App\Domain\Strategy\Models\StrategySearch;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/** What happens to a search after it was queued: Sentinel starts, finishes or fails it (`strategy:searches`), the owner stops it. */
final class RecordSearch
{
    public function start(StrategySearch $s): void
    {
        $this->expect($s, [SearchStatus::Queued]);
        $s->update(['status' => SearchStatus::Running, 'started_at' => now()]);
    }

    /** @param array<string, mixed> $result Sentinel publiclab/search.py report() */
    public function finish(StrategySearch $s, array $result): void
    {
        $this->expect($s, [SearchStatus::Queued, SearchStatus::Running]);
        foreach (['tests', 'days', 'base'] as $k) {
            if (! isset($result[$k])) {
                throw new InvalidArgumentException("The result has no {$k}.");
            }
        }
        $s->update(['status' => SearchStatus::Done, 'result' => $result, 'tests' => count($result['tests']), 'error' => null, 'finished_at' => now(),
            'learn_from' => $result['days']['from'], 'learn_to' => $result['days']['to'],
            'exam_from' => $result['exam']['from'] ?? null, 'exam_to' => $result['exam']['to'] ?? null]);
        File::delete($s->planFile());
    }

    public function fail(StrategySearch $s, string $why): void
    {
        $this->expect($s, [SearchStatus::Queued, SearchStatus::Running]);
        $s->update(['status' => SearchStatus::Failed, 'error' => mb_substr($why, 0, 500), 'finished_at' => now()]);
        File::delete($s->planFile());
    }

    /** The owner's Stop: the row is stopped at once, and the note ends Sentinel's process within a day of prices. */
    public function stop(StrategySearch $s): void
    {
        if (! $s->status->isOpen()) {
            return;
        }
        if ($s->status === SearchStatus::Running) {
            File::ensureDirectoryExists(StrategySearch::folder());
            File::put(StrategySearch::folder().'/stop-'.$s->id, '');
        }
        $s->update(['status' => SearchStatus::Stopped, 'finished_at' => now()]);
        File::delete($s->planFile());
    }

    /** @return list<int> searches left 'running' with no process behind them */
    public function failStale(int $minutes): array
    {
        return StrategySearch::where('status', SearchStatus::Running)->where('started_at', '<', now()->subMinutes($minutes))->get()
            ->each(fn ($s) => $this->fail($s, "Stopped: no result after {$minutes} minutes. Start it again to retry."))->pluck('id')->all();
    }

    private function expect(StrategySearch $s, array $from): void
    {
        if (! in_array($s->status, $from, true)) {
            throw new InvalidArgumentException('Search #'.$s->id.' is '.$s->status->value.'.');
        }
    }
}
