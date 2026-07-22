<?php

namespace App\Livewire\Market\Detail;

use App\Domain\MarketData\Structure\Query\PriceStructureReadModel;
use Livewire\Component;

/**
 * Section 3 · Price Structure — what price is doing. Trend, structure and smart-money sub-cards.
 *
 * ACTIVATED 2026-07-21 (Sprint 1). Reads the existing Price Structure engine's stored facts through
 * PriceStructureReadModel; it detects nothing and writes nothing. Any field the engine has not
 * produced stays null and renders the spec's placeholder — the card degrades per field, so a
 * partially-derived symbol shows what exists rather than nothing or, worse, something invented.
 */
class PriceStructureCard extends Component
{
    public string $symbol = '';

    public function render(PriceStructureReadModel $structure)
    {
        return view('livewire.market.detail.price-structure-card', [
            'ps' => $structure->for($this->symbol),
        ]);
    }
}
