<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Contracts\CommentaryEngine;
use App\Domain\MarketData\Models\OptionChainCommentarySnapshot;
use App\Domain\MarketData\Services\CommentaryValidation;
use App\Domain\MarketData\Services\OptionChainMigration;
use App\Livewire\Market\Concerns\RendersOiMigration;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * MD-3 Phase 4 — OI Replay. Reconstructs any past session capture-by-capture from
 * persisted data only (no live recalculation), with a scrubber + playback. Reuses
 * the terminal panels (via the shared partial) for each frame. Sharable via URL
 * (?instrument=&date=&time=).
 */
#[Layout('layouts.terminal')]
class OiReplay extends Component
{
    use RendersOiMigration;

    #[Url]
    public string $instrument = 'NIFTY';

    #[Url]
    public string $date = '';

    #[Url]
    public ?string $time = null;

    public int $frameIndex = 0;

    public bool $playing = false;

    public int $speed = 1;

    public function mount(OptionChainMigration $migration): void
    {
        $instruments = collect(config('marketdata.capture.underlyings', []))->pluck('name');
        if ($instruments->isNotEmpty() && ! $instruments->contains($this->instrument)) {
            $this->instrument = (string) $instruments->first();
        }
        if ($this->date === '') {
            $this->date = (string) ($migration->availableDates($this->instrument)->first() ?? '');
        }

        $frames = $migration->frames($this->instrument, $this->date);
        $idx = $this->time ? $frames->search(fn ($f) => $f['time'] === $this->time) : false;
        $this->frameIndex = $idx !== false ? $idx : max(0, $frames->count() - 1);
    }

    public function setInstrument(string $i, OptionChainMigration $migration): void
    {
        $this->instrument = $i;
        $this->date = (string) ($migration->availableDates($i)->first() ?? '');
        $this->frameIndex = 0;
        $this->time = null;
        $this->playing = false;
    }

    public function setDate(string $d): void
    {
        $this->date = $d;
        $this->frameIndex = 0;
        $this->time = null;
        $this->playing = false;
    }

    public function setSpeed(int $s): void
    {
        $this->speed = in_array($s, [1, 2, 5, 10], true) ? $s : 1;
    }

    public function togglePlay(): void
    {
        $this->playing = ! $this->playing;
    }

    /** Advance the replay; called once/second by the Alpine timer while playing. */
    public function step(OptionChainMigration $migration): void
    {
        $last = max(0, $migration->frames($this->instrument, $this->date)->count() - 1);
        $this->frameIndex = min($last, $this->frameIndex + max(1, $this->speed));
        if ($this->frameIndex >= $last) {
            $this->playing = false;
        }
    }

    public function stepBack(): void
    {
        $this->frameIndex = max(0, $this->frameIndex - 1);
        $this->playing = false;
    }

    public function jumpToCapture(int $captureId, OptionChainMigration $migration): void
    {
        $idx = $migration->frames($this->instrument, $this->date)->search(fn ($f) => $f['id'] === $captureId);
        if ($idx !== false) {
            $this->frameIndex = $idx;
            $this->playing = false;
        }
    }

    public function render(OptionChainMigration $migration, CommentaryEngine $engine, CommentaryValidation $validation)
    {
        $instruments = collect(config('marketdata.capture.underlyings', []))->pluck('name');
        $dates = $migration->availableDates($this->instrument);
        $frames = $migration->frames($this->instrument, $this->date);
        $this->frameIndex = $frames->isEmpty() ? 0 : max(0, min($frames->count() - 1, $this->frameIndex));

        $view = null;
        $commentary = null;
        $tableRows = [];
        $tone = 'neutral';

        if ($frames->isNotEmpty()) {
            $view = $migration->asOf($this->instrument, $frames[$this->frameIndex]['id']);
            if ($view !== null) {
                $commentary = $engine->generate($view);
                $tableRows = $this->tableRows($view);
                $tone = $this->tone($view->structure->classification);
                $this->time = $frames[$this->frameIndex]['time'];
            }
        }

        $snapshots = OptionChainCommentarySnapshot::with('capture')
            ->where('instrument', $this->instrument)->whereDate('trade_date', $this->date)
            ->orderBy('capture_id')->get();

        // Validation outcome per snapshot (Phase 4B) — keyed by capture for the timeline + current callout.
        $outcomes = $snapshots->mapWithKeys(fn ($snap) => [$snap->capture_id => $validation->outcomeFor($snap)]);
        $currentId = $frames->isNotEmpty() ? $frames[$this->frameIndex]['id'] : null;

        return view('livewire.market.oi-replay', [
            'instruments' => $instruments,
            'dates' => $dates,
            'frames' => $frames,
            'view' => $view,
            'commentary' => $commentary,
            'tableRows' => $tableRows,
            'tone' => $tone,
            'snapshots' => $snapshots,
            'outcomes' => $outcomes,
            'currentOutcome' => $currentId ? ($outcomes[$currentId] ?? null) : null,
            'atLast' => $frames->isNotEmpty() && $this->frameIndex === $frames->count() - 1,
        ]);
    }
}
