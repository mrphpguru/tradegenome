<?php

namespace App\Livewire\Market\Detail;

use App\Domain\MarketData\Evidence\Query\MarketEvidenceReadModel;
use Livewire\Component;

/**
 * Section 6 · Evidence — factual market evidence, never a verdict.
 *
 * ACTIVATED 2026-07-21 (Sprint 4). An aggregation over the Price Structure, Option Structure and
 * Liquidity read models — it runs no detector and computes no market primitive. Fields whose
 * source engine cannot produce a reading stay null and render the spec's placeholder.
 */
class EvidenceCard extends Component
{
    public string $symbol = '';

    public function render(MarketEvidenceReadModel $evidence)
    {
        return view('livewire.market.detail.evidence-card', [
            'ev' => $evidence->for($this->symbol),
        ]);
    }
}
