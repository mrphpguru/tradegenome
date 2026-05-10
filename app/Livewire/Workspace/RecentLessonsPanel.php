<?php

namespace App\Livewire\Workspace;

use App\Domain\Review\Models\ExecutionReviewVersion;
use Livewire\Component;

class RecentLessonsPanel extends Component
{
    public function render()
    {
        return view('livewire.workspace.recent-lessons-panel', [
            'lessons' => ExecutionReviewVersion::query()
                ->with(['review.execution'])
                ->whereHas('review', fn ($query) => $query->where('user_id', auth()->id()))
                ->whereNotNull('lesson_learned')
                ->where('lesson_learned', '<>', '')
                ->latest('submitted_at')
                ->limit(5)
                ->get(),
        ]);
    }
}
