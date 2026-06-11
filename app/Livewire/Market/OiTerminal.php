<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Contracts\CommentaryEngine;
use App\Domain\MarketData\Services\OptionChainMigration;
use App\Livewire\Market\Concerns\RendersOiMigration;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * MD-3 Phase 3 — the institutional OI-migration terminal. Dark, dense, polling read
 * surface assembled from the migration engine + commentary engine. Desktop-first.
 */
#[Layout('layouts.terminal')]
class OiTerminal extends Component
{
    use RendersOiMigration;

    public string $instrument = 'NIFTY';

    public function setInstrument(string $i): void
    {
        $this->instrument = $i;
        $this->search = '';
    }

    public function render(OptionChainMigration $migration, CommentaryEngine $engine)
    {
        $instruments = collect(config('marketdata.capture.underlyings', []))->pluck('name');
        if ($instruments->isNotEmpty() && ! $instruments->contains($this->instrument)) {
            $this->instrument = (string) $instruments->first();
        }

        $view = $migration->today($this->instrument);
        $commentary = $view ? $engine->generate($view) : null;

        return view('livewire.market.oi-terminal', [
            'instruments' => $instruments,
            'view' => $view,
            'commentary' => $commentary,
            'tableRows' => $view ? $this->tableRows($view) : [],
            'tone' => $view ? $this->tone($view->structure->classification) : 'neutral',
        ]);
    }
}
