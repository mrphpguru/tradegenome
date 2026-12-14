<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\SentinelCharts;
use InvalidArgumentException;
use Livewire\Component;

/** Sentinel charts card on the Operations Center (mockup 116): each chart's state and the owner's one-click restart. */
class SentinelChartsCard extends Component
{
    public ?string $done = null;

    public function restart(string $key, SentinelCharts $charts): void
    {
        abort_unless(auth()->user()?->isSuperAdmin() === true, 403);
        try {
            $charts->restart([$key], auth()->user()->name);
        } catch (InvalidArgumentException $e) {
            $this->addError('charts', $e->getMessage());

            return;
        }
        $this->done = $key === 'all' ? 'Asked the Feed Guard to restart every chart, one at a time.' : 'Asked the Feed Guard to restart that chart.';
    }

    public function render(SentinelCharts $charts)
    {
        return view('livewire.market.sentinel-charts-card', [
            'rows' => $charts->rows(),
            'busy' => $charts->busy(),
            'asked' => $charts->lastAsked(),
            'owner' => auth()->user()?->isSuperAdmin() === true,
        ]);
    }
}
