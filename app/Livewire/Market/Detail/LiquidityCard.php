<?php

namespace App\Livewire\Market\Detail;

use App\Domain\MarketData\Liquidity\Query\LiquidityCardReadModel;
use Livewire\Component;

/**
 * Section 5 · Liquidity — where the important liquidity sits relative to price.
 *
 * ACTIVATED 2026-07-21 (Sprint 3). Projects LiquidityEngine::analyze() through
 * LiquidityCardReadModel; it runs no detector and scores nothing. The engine's honest degradation
 * (NO_PRICE_DATA / WARMUP) passes straight through as placeholders.
 */
class LiquidityCard extends Component
{
    public string $symbol = '';

    public function render(LiquidityCardReadModel $liquidity)
    {
        return view('livewire.market.detail.liquidity-card', [
            'lq' => $liquidity->for($this->symbol),
        ]);
    }
}
