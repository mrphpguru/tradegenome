<?php

namespace App\Livewire\Insights;

use App\Domain\Insights\Services\InsightService;
use App\Domain\Strategy\Models\Strategy;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * AN-2 Strategy Pages insight surface.
 *
 * Renders narrative evolution cards on `strategies.show`. Single-version
 * strategies produce zero cards and the panel hides itself entirely —
 * no "evolution not available yet" placeholder, because the version list
 * elsewhere on the page already conveys the same information.
 */
class StrategyEvolutionPanel extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $strategyId;

    public function mount(Strategy $strategy): void
    {
        $this->authorize('view', $strategy);
        $this->strategyId = $strategy->id;
    }

    public function render(InsightService $insights)
    {
        $strategy = Strategy::query()
            ->where('id', $this->strategyId)
            ->where('user_id', auth()->id())
            ->firstOrFail();

        $cards = $insights->forStrategyShow($strategy);

        return view('livewire.insights.strategy-evolution-panel', [
            'cards' => $cards,
        ]);
    }
}
