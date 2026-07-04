<?php

namespace App\Livewire\Lab;

use App\Domain\MarketData\Structure\Strategy\CreateStrategyFromPlaybook;
use App\Domain\MarketData\Structure\Strategy\PlaybookCatalog;
use Livewire\Component;

/**
 * "New strategy → from a House Playbook" (todo Phase A). A Playbook is the *source*; Strategy Factory
 * is the destination. Picking one creates a normal, editable StrategyDefinition and drops the trader
 * onto the existing Strategy detail — no parallel Playbooks module. From there it edits, backtests
 * (via the fact engine), forward-tests and deploys through the exact existing workflow.
 */
class PlaybookSource extends Component
{
    public string $symbol = 'NIFTY';

    public string $timeframe = 'm5';

    public array $symbols = ['NIFTY', 'BANKNIFTY', 'SENSEX', 'CRUDEOIL', 'GOLD', 'NATURALGAS', 'SILVER'];

    public array $timeframes = ['m1', 'm3', 'm5', 'm15', 'm30', 'h1', 'd1'];

    public function use(string $slug, CreateStrategyFromPlaybook $action)
    {
        $strategy = $action->create($slug, $this->symbol, $this->timeframe, auth()->user());

        return $this->redirectRoute('lab.strategy', ['strategy' => $strategy->id], navigate: true);
    }

    public function render()
    {
        $playbooks = collect(PlaybookCatalog::all())->map(fn ($p, $slug) => [
            'slug' => $slug,
            'name' => $p->name,
            'direction' => $p->direction,
            'conditions' => collect($p->entry)->map(fn ($c) => strtoupper(str_replace('_', ' ', $c['type'])).(isset($c['dir']) ? ' ('.$c['dir'][0].')' : ''))->all(),
            'risk' => '1:'.rtrim(rtrim((string) $p->targetR, '0'), '.').' RR · '.$p->stopPct.'% stop',
        ])->values();

        return view('livewire.lab.playbook-source', ['playbooks' => $playbooks]);
    }
}
