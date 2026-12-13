<?php

namespace App\Livewire\PublicLab;

use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** The concept lessons (doc 111 §10.17): short lessons on the ideas the tested rules use. */
#[Layout('layouts.lab')]
class LearnIndex extends Component
{
    public function render(LabSnapshotRepository $snapshots)
    {
        return view('livewire.public-lab.learn-index', ['lessons' => $snapshots->concepts()])
            ->title('Learn the ideas behind the tests · TradeGenome Lab');
    }
}
