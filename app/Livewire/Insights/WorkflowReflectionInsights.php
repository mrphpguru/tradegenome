<?php

namespace App\Livewire\Insights;

use App\Domain\Insights\Services\InsightService;
use App\Models\User;
use Livewire\Component;

/**
 * AN-2 Workflow Reflection insight surface — operational rhythm
 * awareness, mounted on the trader dashboard.
 *
 * The three cards always render (rhythm/entry/ergonomics). When data
 * is sparse they display the explicit "not enough data yet" copy so
 * absence becomes feedback rather than silence.
 *
 * Authorization is implicit — the dashboard is already auth+verified
 * gated and the component reads only the currently-authenticated user.
 */
class WorkflowReflectionInsights extends Component
{
    public function render(InsightService $insights)
    {
        $user = User::query()->findOrFail(auth()->id());

        return view('livewire.insights.workflow-reflection-insights', [
            'cards'              => $insights->forWorkflowReflection($user),
            'planAdherenceCards' => $insights->forPlanAdherence($user),
        ]);
    }
}
