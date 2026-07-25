<?php

namespace App\Livewire\Market\Detail;

use App\Domain\MarketData\Structure\Query\PriceStructureReadModel;
use Livewire\Attributes\Reactive;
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

    /** The page timeframe (PD-1) — reactive, so a chart timeframe change re-renders this card. */
    #[Reactive]
    public string $timeframe = '15m';

    public function render(PriceStructureReadModel $structure)
    {
        return view('livewire.market.detail.price-structure-card', [
            'ps' => $structure->for($this->symbol, $this->timeframe),
        ]);
    }
}
