<?php

namespace App\Livewire\Strategies;

use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Strategy\Repositories\Contracts\StrategyRepository;
use Livewire\Component;

class StrategyIndex extends Component
{
    public function render(StrategyRepository $strategies, StrategyExecutionRepository $executions)
    {
        $list = $strategies->listForUser(auth()->id())->load('versions');

        $statsById = [];
        foreach ($list as $strategy) {
            $statsById[$strategy->id] = $executions->aggregatesForStrategy($strategy->id);
        }

        return view('livewire.strategies.strategy-index', [
            'strategies' => $list,
            'statsById'  => $statsById,
        ]);
    }
}
