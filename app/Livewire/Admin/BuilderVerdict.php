<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Services\BuilderJobs;
use Livewire\Component;

/**
 * The factory's verdict on a draft, in the builder (SB-4 P3; owner 18 Dec 2026 "when I can see it in the builder"):
 * every reading tested with buys / sells and its result before and after costs, the cost against the stop, "Open"
 * to load a reading into the builder, and "Test again". Its own component, so its waiting never redraws the form.
 */
class BuilderVerdict extends Component
{
    public int $draftId;

    public ?int $asked = null;

    public function mount(int $draftId): void
    {
        abort_unless(auth()->user()?->isSuperAdmin() === true, 403);
        $this->draftId = $draftId;
    }

    public function testAgain(BuilderJobs $jobs): void
    {
        if ($jobs->factory($this->draftId, (int) auth()->id()) !== null) {
            $this->asked = (int) (microtime(true) * 1000);
        }
    }

    public function open(string $key): void
    {
        $this->dispatch('builder-open-reading', key: $key)->to(StrategyBuilder::class);
    }

    public function render()
    {
        $v = LabRuleDraft::find($this->draftId)?->verdict;
        if ($this->asked !== null && ($v['made_ms'] ?? 0) >= $this->asked) {
            $this->asked = null;
        }

        return view('livewire.admin.builder-verdict', ['v' => $v, 'waiting' => $this->asked !== null]);
    }
}
