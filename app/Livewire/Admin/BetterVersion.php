<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Actions\RetireRuleDraft;
use App\Domain\PublicLab\Actions\SaveSearchWinner;
use App\Domain\PublicLab\Actions\StartSearch;
use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Support\SearchDesk;
use App\Domain\PublicLab\Support\SearchReport;
use App\Domain\Strategy\Actions\RecordSearch;
use App\Domain\Strategy\Enums\SearchStatus;
use App\Domain\Strategy\Models\StrategySearch;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * "Find a better version" (mockup 129, owner 26 Dec 2026): choose what a search may try on one version, watch it, and read
 * what survived. The search runs in Sentinel (publiclab/search.py); this page only reads its progress and its result.
 */
#[Layout('components.app-layout')]
class BetterVersion extends Component
{
    #[Locked]
    public int $draftId;

    /** @var array<string, list<int>> setting id => the places of the values it may try */
    #[Locked]
    public array $on = [];

    #[Locked]
    public ?string $edit = null;

    /** Set the next search up although a finished one can be read. */
    #[Url(except: false)]
    public bool $again = false;

    public function mount(int $draft, SearchDesk $desk): void
    {
        $this->draftId = $draft;
        $d = $this->draft();
        abort_unless($d->status === LabDraftStatus::Approved && $d->version && $d->archived_at === null, 404);
        $this->on = $desk->of($d)['on'] ?? [];
    }

    public function tile(string $id, SearchDesk $desk): void
    {
        $this->edit = $this->edit === $id ? null : $id;
        if ($this->edit !== null && ($this->on[$id] ?? null) === []) {
            $this->on[$id] = $this->valuesOf($id, $desk);
        }
    }

    public function value(string $id, int $i, SearchDesk $desk): void
    {
        if (in_array($i, $this->valuesOf($id, $desk), true)) {
            $now = in_array($i, $this->on[$id], true) ? array_diff($this->on[$id], [$i]) : [...$this->on[$id], $i];
            sort($now);
            $this->on[$id] = array_values($now);
        }
    }

    public function whole(string $id, SearchDesk $desk): void
    {
        $this->on[$id] = $this->on[$id] === [] ? $this->valuesOf($id, $desk) : [];
    }

    public function start(StartSearch $start): void
    {
        $this->attempt(function () use ($start) {
            $start($this->draft(), $this->on, auth()->user());
            [$this->again, $this->edit] = [false, null];
        });
    }

    public function stop(RecordSearch $record): void
    {
        if ($s = SearchDesk::latest($this->draft())) {
            $record->stop($s);
        }
    }

    public function save(SaveSearchWinner $save, bool $further = false)
    {
        return $this->attempt(function () use ($save, $further) {
            $to = $save($this->finished(), $this->draft(), auth()->user());

            return $this->redirect($further ? route('system.strategy-search', ['draft' => $to->id]) : route('system.lab-requests', ['draft' => $to->id]), navigate: true);
        });
    }

    /** No better version found: once more, with the trade itself. */
    public function retry(SearchDesk $desk): void
    {
        $this->again = true;
        $this->on = $desk->of($this->draft())['on'] ?? [];
    }

    public function archive(RetireRuleDraft $retire)
    {
        $retire->archive($this->draft(), auth()->user());

        return $this->redirect(route('system.lab-requests'), navigate: true);
    }

    public function render(SearchDesk $desk, SearchReport $report)
    {
        $draft = $this->draft();
        $s = SearchDesk::latest($draft);
        $phase = match (true) {
            $s?->status->isOpen() => 'run',
            $s?->status === SearchStatus::Done && ! $this->again => 'done',
            default => 'before',
        };

        return view('livewire.admin.better-version', ['draft' => $draft, 'n' => $n = $draft->version->version_number, 'phase' => $phase, 'search' => $s]
            + match ($phase) {
                'before' => ['desk' => $d = $desk->of($draft), 'map' => $d ? $report->before($draft, $d) : null, 'problem' => $s?->status === SearchStatus::Failed ? $s->error : null],
                'run' => $report->running($draft, $s),
                'done' => $report->done($draft, $s),
            });
    }

    private function draft(): LabRuleDraft
    {
        return LabRuleDraft::with('version')->findOrFail($this->draftId);
    }

    private function finished(): StrategySearch
    {
        $s = SearchDesk::latest($this->draft());

        return $s?->status === SearchStatus::Done ? $s : throw new InvalidArgumentException('The search has not finished.');
    }

    /** @return list<int> */
    private function valuesOf(string $id, SearchDesk $desk): array
    {
        $s = collect($desk->of($this->draft())['space'] ?? [])->firstWhere('id', $id);

        return array_keys($s['values'] ?? []);
    }

    private function attempt(callable $f): mixed
    {
        try {
            return $f();
        } catch (InvalidArgumentException $e) {
            $this->addError('search', $e->getMessage());

            return null;
        }
    }
}
