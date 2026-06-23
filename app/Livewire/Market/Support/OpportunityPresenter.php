<?php

namespace App\Livewire\Market\Support;

use App\Domain\MarketData\Opportunity\DTOs\OpportunityResult;

/**
 * OE-1 · the ONLY translator from the Opportunity Engine's system output to the
 * Current Opportunity card's OE-owned fields. Like MarketStatePresenter for MSE, all
 * card-facing strings live here, so the forbidden-vocabulary guard only has to cover
 * this one class (plus the catalog's factual evidence/thesis). Descriptive only — no
 * advice, no prediction, no judgment.
 */
final class OpportunityPresenter
{
    private const NO_DATA = 'Not enough data yet';

    /** Opportunity Name — the matched setup's display label, or an honest empty state. */
    public function name(OpportunityResult $result): string
    {
        return $result->primary?->name ?? 'No active setup';
    }

    /** Pattern — the same display label the card shows beside "Pattern:". */
    public function pattern(OpportunityResult $result): string
    {
        return $result->primary?->name ?? '—';
    }

    /** Opportunity Thesis — ≤2 factual lines from the matched setup; null when none. */
    public function thesis(OpportunityResult $result): ?string
    {
        return $result->primary?->thesis;
    }

    /**
     * Evidence bullets — the setup's factual observations (already vocab-guarded).
     *
     * @return array<int, string>
     */
    public function evidence(OpportunityResult $result): array
    {
        if ($result->primary === null) {
            return [];
        }

        return array_map(static fn ($e) => $e->label, $result->primary->evidence);
    }

    /** Reliability — the trader's own win rate + sample, or the honest empty state. */
    public function reliability(OpportunityResult $result): string
    {
        $reliability = $result->primary?->reliability;

        if ($reliability === null || ! $reliability->sufficient) {
            return self::NO_DATA;
        }

        return $reliability->winRatePercent().'% ('.$reliability->sampleSize.')';
    }

    /** Lifecycle stage word for the bar (Forming…Invalidated); null when no opportunity. */
    public function stage(OpportunityResult $result): ?string
    {
        if ($result->primary === null) {
            return null;
        }

        return ucfirst($result->primary->stage->value);
    }
}
