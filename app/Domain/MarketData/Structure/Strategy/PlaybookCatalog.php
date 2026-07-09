<?php

namespace App\Domain\MarketData\Structure\Strategy;

/**
 * The first house Playbooks (docs/smc-engine-clasic/32, todo Phase B) — named patterns traders think
 * in, each expressed purely as fact-query conditions. Not 100; a handful of good ones. Each is
 * backtestable on stored facts with zero candle scanning. Registered as code-as-config; adding a
 * Playbook is authoring a definition, not writing an engine.
 */
final class PlaybookCatalog
{
    /** Catalog-wide version — bump when a house Playbook's conditions/risk change (provenance). */
    public const VERSION = '1.0';

    /** @return array<string,StructureStrategy> keyed by slug */
    public static function all(): array
    {
        return [
            'bos_fvg_momentum' => new StructureStrategy(
                name: 'BOS + FVG Momentum (long)',
                direction: 'bullish',
                entry: [
                    ['type' => 'bos', 'dir' => 'bullish', 'lookback' => 4],
                    ['type' => 'fvg_live', 'dir' => 'bullish', 'lookback' => 4],
                    ['type' => 'trend', 'dir' => 'bullish'],
                ],
                stopPct: 0.4, targetR: 2.0,
            ),

            'bullish_ob_retest' => new StructureStrategy(
                name: 'Bullish Order Block Retest',
                direction: 'bullish',
                entry: [
                    ['type' => 'price_in_ob', 'dir' => 'bullish'],
                    ['type' => 'trend', 'dir' => 'bullish'],
                ],
                stopPct: 0.5, targetR: 2.5,
            ),

            'bearish_ob_retest' => new StructureStrategy(
                name: 'Bearish Order Block Retest',
                direction: 'bearish',
                entry: [
                    ['type' => 'price_in_ob', 'dir' => 'bearish'],
                    ['type' => 'trend', 'dir' => 'bearish'],
                ],
                stopPct: 0.5, targetR: 2.5,
            ),

            'bos_choch_reversal' => new StructureStrategy(
                name: 'CHoCH Reversal (long)',
                direction: 'bullish',
                entry: [
                    ['type' => 'choch', 'dir' => 'bullish', 'lookback' => 3],
                    ['type' => 'fvg_live', 'dir' => 'bullish', 'lookback' => 5],
                ],
                stopPct: 0.5, targetR: 2.0,
            ),
        ];
    }

    public static function get(string $slug): ?StructureStrategy
    {
        return self::all()[$slug] ?? null;
    }
}
