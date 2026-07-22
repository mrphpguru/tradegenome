<?php

namespace App\Domain\MarketData\Summary\Query;

use App\Domain\MarketData\DTOs\MarketStateResult;
use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Evidence\Query\MarketEvidenceReadModel;
use App\Domain\MarketData\Services\MarketStateEngine;
use App\Domain\MarketData\Summary\DTOs\MarketSummaryRead;

/**
 * Read model for the Market Detail page's Market Summary card.
 *
 * A SUMMARY OF SUMMARIES, not an engine. Two sources, both already built:
 *  - MarketEvidenceReadModel (Sprint 4), itself an aggregation of Price Structure, Option
 *    Structure and Liquidity — reused wholesale for the two health rows;
 *  - MarketStateEngine, the existing Market State Engine, for the state and volatility rows.
 *
 * It performs no market analysis and duplicates no engine logic. Where a source cannot produce a
 * reading the field stays null and the card shows its placeholder.
 *
 * MarketStateEngine reads m5 through the MarketDataProvider seam and treats data older than 15
 * minutes as stale, so Market State and Volatility populate during market hours and are honestly
 * blank outside them. That is the engine reporting its own limits, not a gap papered over.
 */
final class MarketSummaryReadModel
{
    public function __construct(
        private readonly MarketEvidenceReadModel $evidence,
        private readonly MarketStateEngine $state,
    ) {}

    /** @var array<string, MarketSummaryRead> request-lived memo (this read model is bound scoped) */
    private array $memo = [];

    public function for(string $symbol): MarketSummaryRead
    {
        return $this->memo[strtoupper(trim($symbol))] ??= $this->compute($symbol);
    }

    private function compute(string $symbol): MarketSummaryRead
    {
        $symbol = strtoupper(trim($symbol));

        $evidence = $this->evidence->for($symbol);
        $state = $this->state->classify($symbol);

        if (! $evidence->hasData && $state->reason !== null) {
            return MarketSummaryRead::empty();
        }

        return new MarketSummaryRead(
            marketState: $this->marketState($state),
            structureHealth: $evidence->structure,
            optionHealth: $evidence->options,
            volatility: $this->volatility($state),
            overallHealth: $this->overall($evidence->structure, $evidence->options),
            asOf: $evidence->asOf,
            hasData: true,
        );
    }

    /** The engine's own classification and confidence tier, restated. */
    private function marketState(MarketStateResult $state): ?string
    {
        if ($state->reason !== null || $state->primary->state === MarketState::Unknown) {
            return null;
        }

        $label = ucwords(str_replace('_', ' ', $state->primary->state->value));

        return sprintf('%s · %s confidence', $label, $state->primary->tier->value);
    }

    /**
     * Volatility is read off the SAME state classification rather than recomputed: the engine's
     * Compression and Expansion states ARE volatility regimes. Trending and range-bound are not
     * statements about volatility either way, so they report as normal.
     *
     * The underlying ATR percentile (MarketFeatures::atrPctile) would be the richer answer, but it
     * is not exposed on the engine's public result and exposing it would mean modifying the engine.
     */
    private function volatility(MarketStateResult $state): ?string
    {
        if ($state->reason !== null) {
            return null;
        }

        return match ($state->primary->state) {
            MarketState::Compression => 'Compressed',
            MarketState::Expansion => 'Expanding',
            MarketState::Trending, MarketState::RangeBound => 'Normal',
            MarketState::Unknown => null,
        };
    }

    /**
     * Whether the two health reads point the same way. "Mixed" when they disagree — the disagreement
     * is reported, never averaged into a middle value that belongs to neither.
     */
    private function overall(?string $structure, ?string $options): ?string
    {
        $structureDirection = $this->directionOf($structure);
        $optionDirection = $this->directionOf($options);

        if ($structureDirection === null && $optionDirection === null) {
            return null;
        }

        if ($structureDirection === null || $optionDirection === null) {
            return 'Partial · one read only';
        }

        return $structureDirection === $optionDirection
            ? sprintf('Aligned %s', strtolower($structureDirection))
            : 'Mixed · structure and options disagree';
    }

    /** The leading word of an Evidence label ("Bullish · 3 of 4 timeframes" → "Bullish"). */
    private function directionOf(?string $label): ?string
    {
        if ($label === null) {
            return null;
        }

        $word = strtok($label, ' ');

        return in_array($word, ['Bullish', 'Bearish'], true) ? $word : null;
    }
}
