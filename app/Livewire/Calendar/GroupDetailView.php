<?php

namespace App\Livewire\Calendar;

use App\Domain\Execution\Queries\ReplayWorkspaceForTrade;
use Livewire\Component;

/**
 * Phase CAL-1A v2 / REF-1A: full trade-idea detail view inside the
 * day panel. The read model assembles the replay payload; this component
 * only keeps panel state and adapts the payload to the current blade.
 */
class GroupDetailView extends Component
{
    public string $cardKey = '';
    public string $date = '';
    public ?int $expandedLegId = null;

    public function mount(string $cardKey, string $date): void
    {
        $this->cardKey = $cardKey;
        $this->date = $date;
    }

    public function toggleLeg(int $executionId): void
    {
        $this->expandedLegId = $this->expandedLegId === $executionId ? null : $executionId;
    }

    public function render(ReplayWorkspaceForTrade $replay)
    {
        $timezone = auth()->user()->timezone ?? config('app.timezone', 'UTC');
        $workspace = $replay->run($this->cardKey, $this->date, auth()->id(), $timezone);

        return view('livewire.calendar.group-detail-view', [
            'notFound'        => $workspace->notFound,
            'dateLabel'       => $workspace->dateLabel,
            'timezone'        => $workspace->timezone,
            'label'           => $workspace->label,
            'isGroup'         => $workspace->isGroup,
            'executions'      => $workspace->executions,
            'timelineEvents'  => $workspace->timelineEvents,
            'totalPnl'        => $workspace->totalPnl,
            'avgR'            => $workspace->averageR,
            'rangeOpened'     => $workspace->openedAt,
            'rangeClosed'     => $workspace->closedAt,
            'unreviewedCount' => $workspace->unreviewedLegCount,
            'signals'         => $workspace->signals,
            'journals'        => $workspace->journals,
            'evidence'        => $workspace->evidence,
            'evidenceGroups'  => $workspace->evidenceByCategory(),
            'reflection'      => $workspace->reflection,
            'planComparisons' => $workspace->planComparisons,
            'tradePlanComparison' => $workspace->tradePlanComparison,
            'workspaceHref'   => $workspace->workspaceHref,
            'workspaceLabel'  => $workspace->workspaceLabel,
        ]);
    }

}
