<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\InstrumentCockpitAssembler;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * MK-1 Instrument Cockpit (Simple-view MVP). The decision front door reached by
 * clicking an instrument on /admin/markets. Holds only the view toggle; all data
 * comes from the read-only InstrumentCockpitAssembler each render. Pro / DEBRIEF are
 * later phases — the toggle is scaffolded but Pro currently shows a placeholder.
 */
#[Layout('components.app-layout')]
class InstrumentCockpit extends Component
{
    public string $instrument = 'NIFTY';

    public string $view = 'simple';

    public function mount(string $instrument): void
    {
        $this->instrument = strtoupper(trim($instrument));
    }

    public function setView(string $view): void
    {
        $this->view = $view === 'pro' ? 'pro' : 'simple';
    }

    public function render(InstrumentCockpitAssembler $assembler)
    {
        $cockpit = $assembler->assemble((int) auth()->id(), $this->instrument);

        return view('livewire.market.instrument-cockpit', ['c' => $cockpit]);
    }
}
