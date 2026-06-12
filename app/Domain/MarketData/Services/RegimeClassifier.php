<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Models\OptionChainCapture;
use Illuminate\Support\Collection;

/**
 * MD-3 Phase 4D+ — classifies a session's market regime from the front-future path
 * (open→close net move + intraday range), so accuracy can be scored *per regime*.
 * A high overall score over one regime is not validated intelligence — this is what
 * separates "TradeGenome is excellent" from "TradeGenome is excellent on trend-down days".
 *
 * Percentage thresholds (instrument-agnostic heuristics, tunable):
 *  - net |move| ≥ TREND%        → directional (Trending Up / Down)
 *  - else range ≥ VOLATILE%     → Volatile (swung hard, no net direction)
 *  - else range ≤ LOW_VOL%      → Low Volatility
 *  - else                       → Range Bound
 */
final class RegimeClassifier
{
    private const TREND = 0.5;      // net open→close %
    private const VOLATILE = 1.5;   // intraday range %
    private const LOW_VOL = 0.4;    // intraday range %

    public const REGIMES = ['Trending Up', 'Trending Down', 'Volatile', 'Range Bound', 'Low Volatility'];

    /** @var array<string, string> memo of "instrument|date" → regime */
    private array $cache = [];

    public function classify(string $instrument, string $date): string
    {
        $key = $instrument.'|'.$date;

        return $this->cache[$key] ??= $this->compute($instrument, $date);
    }

    private function compute(string $instrument, string $date): string
    {
        $prices = OptionChainCapture::query()
            ->where('underlying', $instrument)->where('source', 'kotak')
            ->whereDate('captured_at', $date)->whereNotNull('future_ref')
            ->orderBy('captured_at')->pluck('future_ref')
            ->map(fn ($p) => (float) $p)->filter(fn ($p) => $p > 0)->values();

        if ($prices->count() < 2) {
            return 'Unknown';
        }

        $open = $prices->first();
        $net = ($prices->last() - $open) / $open * 100;
        $range = ($prices->max() - $prices->min()) / $open * 100;

        return $this->label($net, $range);
    }

    private function label(float $net, float $range): string
    {
        if (abs($net) >= self::TREND) {
            return $net > 0 ? 'Trending Up' : 'Trending Down';
        }
        if ($range >= self::VOLATILE) {
            return 'Volatile';
        }
        if ($range <= self::LOW_VOL) {
            return 'Low Volatility';
        }

        return 'Range Bound';
    }

    /**
     * Bucket a set of commentary outcomes (already tagged with their session regime)
     * into per-regime accuracy rows, ordered by the canonical regime list.
     *
     * @param  Collection<int, array{regime: string, scored: bool, correct: bool}>  $tagged
     * @return array<int, array{regime: string, signals: int, scored: int, accuracy: ?int}>
     */
    public function breakdown(Collection $tagged): array
    {
        $rows = $tagged->groupBy('regime')->map(function (Collection $g, string $regime) {
            $scored = $g->where('scored', true);

            return [
                'regime' => $regime,
                'signals' => $g->count(),
                'scored' => $scored->count(),
                'accuracy' => $scored->count() ? (int) round($scored->where('correct', true)->count() / $scored->count() * 100) : null,
            ];
        });

        $order = array_flip([...self::REGIMES, 'Unknown']);

        return $rows->sortBy(fn ($r) => $order[$r['regime']] ?? 99)->values()->all();
    }
}
