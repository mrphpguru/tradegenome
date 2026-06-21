<?php

namespace App\Livewire\Market\Support;

use App\Domain\MarketData\Liquidity\DTOs\Barrier;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityEvent;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityMap;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\DTOs\MarketContext;

/**
 * LE-1A Step 8 · the ONLY translator from the Liquidity Engine's output to the Current
 * Opportunity card's LE-owned fields. Presentation only — no scoring, no calculations,
 * no business logic. Surfaces conclusions (barrier price + ≤3 "why significant" bullets,
 * the next-thing-to-watch line, the market-context line, the liquidity-map rows) and
 * hides the engine internals (raw strength/freshness/metadata). Degrades honestly.
 */
final class LiquidityPresenter
{
    private const NO_LIQUIDITY = 'No significant liquidity nearby';

    /**
     * @return array{price: string, whySignificant: array<int, string>}
     */
    public function barrier(Barrier $barrier): array
    {
        return [
            'price' => $barrier->hasZone() ? number_format($barrier->zone->price) : '—',
            'whySignificant' => array_slice($barrier->whySignificant, 0, 3), // UI rule: max 3 bullets
        ];
    }

    public function nextEvent(?LiquidityEvent $event): string
    {
        return $event?->label ?? self::NO_LIQUIDITY;
    }

    public function marketContext(?MarketContext $context): string
    {
        return $context?->label ?? 'In open space';
    }

    /**
     * Curated liquidity-map rows for the ladder, with the live price inserted as a
     * marker between the above/below zones. `width` is relative strength as a percent (a
     * visual encoding, not a shown score); `side` colours the bar; `swept` strikes it
     * through; `marker` flags the Current Price line. Raw scores / freshness / metadata
     * are NOT exposed. The map builder already limits this to a handful of zones.
     *
     * @return array<int, array{price: string, role: string, width: int, side: string, swept: bool, marker: bool}>
     */
    public function map(LiquidityMap $map, float $currentPrice): array
    {
        $rows = [];
        $priceShown = false;

        foreach ($map->zones as $z) { // zones are ordered by price desc
            if (! $priceShown && $z->price < $currentPrice) {
                $rows[] = $this->currentPriceRow($currentPrice);
                $priceShown = true;
            }
            $rows[] = [
                'price' => number_format($z->price),
                'role' => ucfirst($z->role->value),
                'width' => (int) round($z->strength * 100),
                'side' => $z->direction->value, // above | below | at
                'swept' => $z->swept,
                'marker' => false,
            ];
        }

        if (! $priceShown) {
            $rows[] = $this->currentPriceRow($currentPrice);
        }

        return $rows;
    }

    /** @return array{price: string, role: string, width: int, side: string, swept: bool, marker: bool} */
    private function currentPriceRow(float $currentPrice): array
    {
        return ['price' => number_format($currentPrice), 'role' => 'Current Price', 'width' => 0, 'side' => 'at', 'swept' => false, 'marker' => true];
    }
}
