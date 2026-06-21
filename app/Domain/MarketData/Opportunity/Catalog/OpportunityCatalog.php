<?php

namespace App\Domain\MarketData\Opportunity\Catalog;

use App\Domain\MarketData\DTOs\MarketFeatures;
use App\Domain\MarketData\DTOs\MarketStateResult;
use App\Domain\MarketData\DTOs\StateEvidence;
use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Opportunity\DTOs\OpportunitySetup;
use App\Domain\MarketData\Opportunity\Enums\OpportunityDirection;

/**
 * OE-1 · the catalog — the four approved, state-gated opportunity setups, each a pure
 * data definition (matcher lives in a closure, no engine branches). When no setup
 * clears the detector floor the engine emits the honest NoOpportunity result
 * (OpportunityResult::noOpportunity) — that sentinel is the catalog's "nothing here"
 * answer; there is no fabricated fifth state.
 *
 * Every fit/evidence/thesis is price-only and instrument-agnostic (ATR-relative /
 * ratio / percentile), gated by the MSE state the setup can exist in. No liquidity
 * (LE-1) and no option-chain inputs.
 */
final class OpportunityCatalog
{
    /** Net move (ATR units) treated as a fully-developed directional move. */
    private const TREND_MOVE_ATR = 2.0;

    /** @return array<string, OpportunitySetup> keyed by setup key */
    public function all(): array
    {
        $setups = [
            $this->pullbackContinuation(),
            $this->breakdownTest(),
            $this->rangeExpansion(),
            $this->trendExhaustion(),
        ];

        $map = [];
        foreach ($setups as $setup) {
            $map[$setup->key] = $setup;
        }

        return $map;
    }

    public function find(string $key): ?OpportunitySetup
    {
        return $this->all()[$key] ?? null;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Setups
    // ─────────────────────────────────────────────────────────────────────────

    private function pullbackContinuation(): OpportunitySetup
    {
        return new OpportunitySetup(
            key: 'pullback_continuation',
            displayName: 'Pullback Continuation',
            validStates: [MarketState::Trending],
            assessor: function (MarketStateResult $r, MarketFeatures $f): OpportunityAssessment {
                $up = $f->netMoveAtr >= 0;
                // Clean, efficient established trend → a with-trend continuation reads strongest.
                $fit = 0.65 * $this->sat($f->directionalRatio)
                    + 0.35 * $this->sat(abs($f->netMoveAtr) / self::TREND_MOVE_ATR);

                return new OpportunityAssessment(
                    fit: $this->sat($fit),
                    direction: $up ? OpportunityDirection::Bull : OpportunityDirection::Bear,
                    thesis: 'Price is pausing inside an established '.($up ? 'up' : 'down').'-trend.',
                    evidence: [
                        new StateEvidence('Directional efficiency '.$this->num($f->directionalRatio, 2), 0.4),
                        new StateEvidence('Net move '.$this->num(abs($f->netMoveAtr), 1).'× ATR over the trend window', 0.35),
                        new StateEvidence('Trend direction '.($up ? 'up' : 'down'), 0.25),
                    ],
                );
            },
        );
    }

    private function breakdownTest(): OpportunitySetup
    {
        return new OpportunitySetup(
            key: 'breakdown_test',
            displayName: 'Breakdown Test',
            validStates: [MarketState::RangeBound, MarketState::Trending],
            assessor: function (MarketStateResult $r, MarketFeatures $f): OpportunityAssessment {
                $state = $r->primary->state;
                $down = $f->netMoveAtr < 0;

                if ($state === MarketState::Trending) {
                    // Only a down-trend tests support; an up-trend is not a breakdown.
                    $fit = $down
                        ? 0.6 * $this->sat($f->directionalRatio) + 0.4 * $this->sat(abs($f->netMoveAtr) / self::TREND_MOVE_ATR)
                        : 0.0;
                    $thesis = 'Price is pressing into support within a down-trend.';
                } else { // RangeBound
                    $fit = 0.5 * $this->sat($f->boundaryTouchesLo / 2)
                        + 0.3 * $this->sat(1 - $f->directionalRatio)
                        + 0.2 * $this->sat($f->rangeContainment);
                    $thesis = 'Price is pressing the lower edge of its range.';
                }

                return new OpportunityAssessment(
                    fit: $this->sat($fit),
                    direction: OpportunityDirection::Bear,
                    thesis: $thesis,
                    evidence: [
                        new StateEvidence('Touches at the lower boundary: '.$f->boundaryTouchesLo, 0.4),
                        new StateEvidence('Directional efficiency '.$this->num($f->directionalRatio, 2), 0.3),
                        new StateEvidence('Range containment '.$this->num($f->rangeContainment, 2), 0.3),
                    ],
                );
            },
        );
    }

    private function rangeExpansion(): OpportunitySetup
    {
        return new OpportunitySetup(
            key: 'range_expansion',
            displayName: 'Range Expansion',
            validStates: [MarketState::Compression, MarketState::Expansion],
            assessor: function (MarketStateResult $r, MarketFeatures $f): OpportunityAssessment {
                if ($r->primary->state === MarketState::Compression) {
                    $fit = 0.5 * $this->sat(1 - $f->squeezeRatio)
                        + 0.3 * $this->sat($f->insideBarRun / 3)
                        + 0.2 * $this->sat($f->rangeExpansionRatio - 1);
                    $thesis = 'Range is tightening after a quiet stretch.';
                } else { // Expansion
                    $fit = 0.5 * $this->sat($f->atrPctile)
                        + 0.3 * ($f->atrSlope > 0 ? 1.0 : 0.0)
                        + 0.2 * $this->sat($f->rangeExpansionRatio - 1);
                    $thesis = 'Range is widening versus its recent baseline.';
                }

                return new OpportunityAssessment(
                    fit: $this->sat($fit),
                    direction: OpportunityDirection::Neutral,
                    thesis: $thesis,
                    evidence: [
                        new StateEvidence('ATR percentile '.$this->num($f->atrPctile * 100, 0).'%', 0.4),
                        new StateEvidence('Range expansion ratio '.$this->num($f->rangeExpansionRatio, 2), 0.3),
                        new StateEvidence('Inside-bar run '.$f->insideBarRun, 0.3),
                    ],
                );
            },
        );
    }

    private function trendExhaustion(): OpportunitySetup
    {
        return new OpportunitySetup(
            key: 'trend_exhaustion',
            displayName: 'Trend Exhaustion',
            validStates: [MarketState::Trending],
            assessor: function (MarketStateResult $r, MarketFeatures $f): OpportunityAssessment {
                $up = $f->netMoveAtr >= 0;
                // An extended move with falling efficiency reads as exhaustion (counter-trend lean).
                $fit = 0.65 * $this->sat(1 - $f->directionalRatio)
                    + 0.35 * $this->sat(abs($f->netMoveAtr) / self::TREND_MOVE_ATR);

                return new OpportunityAssessment(
                    fit: $this->sat($fit),
                    direction: $up ? OpportunityDirection::Bear : OpportunityDirection::Bull,
                    thesis: 'A mature '.($up ? 'up' : 'down').'-trend is losing directional efficiency.',
                    evidence: [
                        new StateEvidence('Directional efficiency '.$this->num($f->directionalRatio, 2), 0.4),
                        new StateEvidence('Net move '.$this->num(abs($f->netMoveAtr), 1).'× ATR over the trend window', 0.35),
                        new StateEvidence('Trend direction '.($up ? 'up' : 'down'), 0.25),
                    ],
                );
            },
        );
    }

    // ─────────────────────────────────────────────────────────────────────────

    private function sat(float $x): float
    {
        return max(0.0, min(1.0, $x));
    }

    private function num(float $x, int $decimals): string
    {
        return number_format($x, $decimals);
    }
}
