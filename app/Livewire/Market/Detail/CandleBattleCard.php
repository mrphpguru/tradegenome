<?php

namespace App\Livewire\Market\Detail;

use Livewire\Attributes\Reactive;
use Livewire\Component;

/**
 * Section 13 · Candle Battle — PREVIEW v2.
 *
 * Visual-only. Default fight follows the page Analysis Timeframe. Optional Compare chips
 * (15M / 5M / 1M) stack extra rows without changing the chart. Hardcoded sample — no engine.
 */
class CandleBattleCard extends Component
{
    /** Execution TFs the trader can add beside the page focus. Not D1/H4/H1. */
    public const COMPARE_TFS = ['m15' => '15M', 'm5' => '5M', 'm1' => '1M'];

    public string $symbol = '';

    /** The page timeframe (PD-1) — the focus fight. Chart stays on this. */
    #[Reactive]
    public string $timeframe = 'm15';

    /** Extra compare TFs the trader has turned on (never includes the page TF). */
    public array $compare = [];

    public function toggleCompare(string $tf): void
    {
        if (! array_key_exists($tf, self::COMPARE_TFS) || $tf === $this->timeframe) {
            return;
        }

        if (in_array($tf, $this->compare, true)) {
            $this->compare = array_values(array_filter($this->compare, fn (string $on) => $on !== $tf));

            return;
        }

        $this->compare[] = $tf;
    }

    public function render()
    {
        $fights = $this->sampleFights();
        $focus = $fights[$this->timeframe] ?? $fights['m15'];
        $extras = [];
        foreach ($this->compare as $tf) {
            if ($tf === $this->timeframe) {
                continue;
            }
            $extras[] = $fights[$tf];
        }

        $ladder = collect([$focus, ...$extras])
            ->map(fn (array $row) => $row['label'].' '.strtolower($row['alignment']))
            ->implode(' · ');

        return view('livewire.market.detail.candle-battle-card', [
            'bias' => 'Bullish',
            'focus' => $focus,
            'extras' => $extras,
            'compareTfs' => self::COMPARE_TFS,
            'ladder' => 'Bullish thesis · '.$ladder,
            'observations' => $this->sampleSequence($this->timeframe),
        ]);
    }

    /** @return array<string, array{tf: string, label: string, control: string, trend: string, alignment: string, confirming: bool, buyersPct: int, sellersPct: int}> */
    private function sampleFights(): array
    {
        $row = fn (string $tf, string $control, string $trend, string $alignment, bool $ok, int $buyers, int $sellers) => [
            'tf' => $tf,
            'label' => MarketDetailPage::TIMEFRAMES[$tf] ?? strtoupper($tf),
            'control' => $control,
            'trend' => $trend,
            'alignment' => $alignment,
            'confirming' => $ok,
            'buyersPct' => $buyers,
            'sellersPct' => $sellers,
        ];

        return [
            'd1' => $row('d1', 'Buyers winning', 'Strengthening', 'Confirming', true, 78, 28),
            'h4' => $row('h4', 'Buyers winning', 'Strengthening', 'Confirming', true, 74, 32),
            'h1' => $row('h1', 'Buyers winning', 'Steady', 'Confirming', true, 70, 36),
            'm15' => $row('m15', 'Buyers winning', 'Strengthening', 'Confirming', true, 80, 30),
            'm5' => $row('m5', 'Buyers gaining', 'Strengthening', 'Confirming', true, 68, 42),
            'm1' => $row('m1', 'Sellers winning', 'Shifting', 'Challenged', false, 34, 72),
        ];
    }

    /** @return list<array{time: string, text: string}> */
    private function sampleSequence(string $tf): array
    {
        return match ($tf) {
            'm1' => [
                ['time' => '10:55', 'text' => 'Buyer control'],
                ['time' => '10:56', 'text' => 'Seller attack'],
                ['time' => '10:57', 'text' => 'Seller continuation'],
                ['time' => '10:58', 'text' => 'Buyer response weak'],
                ['time' => '10:59', 'text' => 'Seller expansion'],
                ['time' => '11:00', 'text' => 'Sellers holding'],
            ],
            'm5' => [
                ['time' => '10:40', 'text' => 'Buyer control'],
                ['time' => '10:45', 'text' => 'Seller attack rejected'],
                ['time' => '10:50', 'text' => 'Buyer expansion'],
                ['time' => '10:55', 'text' => 'Buyer continuation'],
                ['time' => '11:00', 'text' => 'Buyers holding'],
            ],
            default => [
                ['time' => '10:15', 'text' => 'Buyer control'],
                ['time' => '10:30', 'text' => 'Seller attack rejected'],
                ['time' => '10:45', 'text' => 'Buyer expansion'],
                ['time' => '11:00', 'text' => 'Buyers holding'],
            ],
        };
    }
}
