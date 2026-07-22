<?php

namespace App\Livewire\Market\Detail;

use App\Domain\MarketData\OptionStructure\Query\OptionStructureReadModel;
use Livewire\Component;

/**
 * Section 4 · Option Structure — derivatives positioning. Option summary and writer behaviour.
 *
 * ACTIVATED 2026-07-21 (Sprint 2). Reads option.* facts the Option Structure engine already stored
 * plus the existing Greeks solver for ATM IV; it detects nothing and writes nothing. Fields the
 * project does not compute stay null and render the spec's placeholder.
 */
class OptionStructureCard extends Component
{
    public string $symbol = '';

    public function render(OptionStructureReadModel $options)
    {
        return view('livewire.market.detail.option-structure-card', [
            'os' => $options->for($this->symbol),
        ]);
    }
}
