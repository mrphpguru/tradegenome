<?php

namespace App\Livewire\Market\Support;

use App\Domain\MarketData\DTOs\MarketStateResult;
use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Enums\StateConfidenceTier;
use App\Domain\MarketData\Enums\StateDirection;

/**
 * MSE-1A · the ONLY translator from engine (system) language to trader language
 * (docs/MSE-1_TRADER_LANGUAGE.md). The domain emits stable enum tokens; this turns
 * them into the desk vocabulary the cockpit shows. All strings live here — no card
 * spells a state inline — and the forbidden-vocabulary guard only has to cover this
 * one class for state copy.
 */
final class MarketStatePresenter
{
    /** Trader-facing state label, e.g. "Trend Day Up". */
    public function label(MarketStateResult $result): string
    {
        $primary = $result->primary;

        return match ($primary->state) {
            MarketState::Trending => $primary->direction === StateDirection::Down ? 'Trend Day Down' : 'Trend Day Up',
            MarketState::RangeBound => 'Range Day',
            MarketState::Expansion => 'Expansion Phase',
            MarketState::Compression => 'Coil / Squeeze',
            MarketState::Unknown => $result->reason === 'WARMUP' ? 'Reading the market…' : 'Not enough data yet',
        };
    }

    /** Short factual sub-label, or null for the Unknown sentinel. */
    public function caption(MarketStateResult $result): ?string
    {
        return match ($result->primary->state) {
            MarketState::Trending => $result->primary->direction === StateDirection::Down
                ? 'Moving down with follow-through'
                : 'Moving up with follow-through',
            MarketState::RangeBound => 'Holding between two levels',
            MarketState::Expansion => 'Range widening vs recent',
            MarketState::Compression => 'Range tightening',
            MarketState::Unknown => null,
        };
    }

    /** "Starting to coil" etc. when a transition is in progress, else null. */
    public function transitionLabel(MarketStateResult $result): ?string
    {
        if ($result->pendingState === null) {
            return null;
        }

        return match ($result->pendingState) {
            MarketState::Trending => 'Starting to trend',
            MarketState::RangeBound => 'Settling into a range',
            MarketState::Expansion => 'Starting to open up',
            MarketState::Compression => 'Starting to coil',
            MarketState::Unknown => null,
        };
    }

    /** Tier as a short display word for the confidence badge; "—" when insufficient. */
    public function tierLabel(StateConfidenceTier $tier): string
    {
        return match ($tier) {
            StateConfidenceTier::High => 'High',
            StateConfidenceTier::Medium => 'Medium',
            StateConfidenceTier::Low => 'Low',
            StateConfidenceTier::Insufficient => '—',
        };
    }

    /**
     * The factual contributors behind the state — the engine's own evidence labels,
     * which are already descriptive and vocab-guarded. Empty when unclassified.
     *
     * @return array<int, string>
     */
    public function contributors(MarketStateResult $result): array
    {
        return array_map(static fn ($evidence) => $evidence->label, $result->primary->evidence);
    }

    /** The qualifier word beside the label; empty for a high-confidence read. */
    public function confidenceWord(StateConfidenceTier $tier): string
    {
        return match ($tier) {
            StateConfidenceTier::High => '',
            StateConfidenceTier::Medium => 'developing',
            StateConfidenceTier::Low => 'mixed / unclear',
            StateConfidenceTier::Insufficient => 'not enough signal yet',
        };
    }
}
