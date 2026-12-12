<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The weekly lab post for the owner to copy (doc 111 §8.9, owner 12 Dec 2026): "N tested, M held up", its picture and
 * link. Built by the T40 publisher (`publiclab weekly`); nothing is sent from here.
 */
#[Layout('components.app-layout')]
class LabWeekly extends Component
{
    public function render(LabSnapshotRepository $snapshots)
    {
        return view('livewire.admin.lab-weekly', ['posts' => $snapshots->weeklyPosts()]);
    }
}
