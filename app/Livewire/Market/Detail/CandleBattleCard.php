<?php

namespace App\Livewire\Market\Detail;

use Livewire\Attributes\Reactive;
use Livewire\Component;

/**
 * Section 13 · Candle Battle — PREVIEW.
 *
 * Visual-only. Hardcoded NIFTY 09:15–09:24 sample so the layout can be signed off before any
 * engine, read model, or poll is wired. Receives the page timeframe so the real slot is already
 * in place; the sequence itself is sample copy, not live bars.
 */
class CandleBattleCard extends Component
{
    public string $symbol = '';

    /** The page timeframe (PD-1) — displayed, not computed. */
    #[Reactive]
    public string $timeframe = 'm15';

    public function render()
    {
        return view('livewire.market.detail.candle-battle-card', [
            'tfLabel' => MarketDetailPage::TIMEFRAMES[$this->timeframe] ?? strtoupper($this->timeframe),
            'bias' => 'Bullish',
            'alignment' => 'Confirming',
            'control' => 'Buyers winning',
            'controlTrend' => 'Strengthening',
            'buyersPct' => 80,
            'sellersPct' => 30,
            'observations' => [
                ['time' => '09:15', 'text' => 'Buyer control'],
                ['time' => '09:16', 'text' => 'Seller attack rejected'],
                ['time' => '09:17', 'text' => 'Buyer response'],
                ['time' => '09:18', 'text' => 'Balanced'],
                ['time' => '09:19', 'text' => 'Seller attack weak'],
                ['time' => '09:20', 'text' => 'Buyer expansion'],
                ['time' => '09:21', 'text' => 'Buyer continuation'],
                ['time' => '09:22', 'text' => 'Seller attack rejected'],
                ['time' => '09:23', 'text' => 'Buyer reclaim'],
                ['time' => '09:24', 'text' => 'Buyer expansion'],
            ],
            'alignmentLine' => 'Bullish thesis · live control confirming',
            'notes' => [
                'Seller attack rejected',
                'Buyers reclaimed',
                'Expansion followed rejection',
            ],
        ]);
    }
}
