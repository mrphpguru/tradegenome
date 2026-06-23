<?php

namespace App\Domain\MarketData\Opportunity\Services;

use App\Domain\MarketData\DTOs\MarketStateResult;
use App\Domain\MarketData\Opportunity\DTOs\OpportunityReading;
use App\Domain\MarketData\Opportunity\DTOs\OpportunitySetup;
use App\Domain\MarketData\Opportunity\Enums\OpportunityStage;

/**
 * OE-1 · the stage machine. Assigns Forming → Confirmed → Active → Expiring →
 * Invalidated to the selected setup, deterministically.
 *
 * Two deterministic paths, no persistence required:
 *  - With a `previous` reading of the same setup, tick-to-tick transitions apply
 *    dwell + hysteresis: a candidate cannot skip stages in one tick (so a single
 *    strong "blip" does not jump Forming → Active), and a single weak tick does not
 *    demote a strong stage (a demote margin guards against flapping).
 *  - Without a previous reading (derive-on-read, the MVP card path), the stage is read
 *    from the current fit plus MSE's own committed/settled signal — MSE has already
 *    applied its dwell to commit the regime, so an established regime with a strong fit
 *    reads as Active rather than perpetually Forming.
 *
 * State-change invalidation: if MSE is transitioning toward a state the setup cannot
 * exist in, the opportunity is Invalidated regardless of fit.
 */
final class OpportunityLifecycle
{
    private const FLOOR = OpportunityDetector::FLOOR; // 0.40 — below this the detector returns nothing
    private const CONFIRM = 0.55;
    private const ACTIVE = 0.70;
    private const DEMOTE_MARGIN = 0.05; // hysteresis: tolerated dip before a stage demotes

    public function stageFor(
        OpportunitySetup $setup,
        float $fit,
        MarketStateResult $state,
        ?OpportunityReading $previous = null,
    ): StageResult {
        $since = $state->stateSince ?? $state->asOf;

        // State-change invalidation — MSE is shifting toward a regime this setup needs none of.
        if ($state->pendingState !== null && ! $setup->appliesTo($state->pendingState)) {
            return new StageResult(OpportunityStage::Invalidated, 0.0, $since);
        }

        $continuation = $previous !== null && $previous->pattern === $setup->key;

        $stage = $continuation
            ? $this->transition($previous->stage, $fit)
            : $this->freshStage($fit, $state);

        return new StageResult($stage, $this->progress($stage, $fit), $since);
    }

    /** Brand-new candidate: derive from fit + MSE's settled signal (no stage skipping). */
    private function freshStage(float $fit, MarketStateResult $state): OpportunityStage
    {
        $established = $state->pendingState === null && $state->transitionProgress === 0.0;

        if (! $established) {
            // Regime still forming under MSE — cap at Confirmed until it settles.
            return $fit >= self::CONFIRM ? OpportunityStage::Confirmed : OpportunityStage::Forming;
        }

        return match (true) {
            $fit >= self::ACTIVE  => OpportunityStage::Active,
            $fit >= self::CONFIRM => OpportunityStage::Confirmed,
            default               => OpportunityStage::Forming,
        };
    }

    /** Continuation of the same setup: dwell-limited promotion, hysteresis on demotion. */
    private function transition(OpportunityStage $previous, float $fit): OpportunityStage
    {
        return match ($previous) {
            OpportunityStage::Forming => match (true) {
                $fit >= self::CONFIRM => OpportunityStage::Confirmed, // one step only — no skip to Active
                $fit >= self::FLOOR   => OpportunityStage::Forming,
                default               => OpportunityStage::Invalidated,
            },
            OpportunityStage::Confirmed => match (true) {
                $fit >= self::ACTIVE                 => OpportunityStage::Active,
                $fit >= self::CONFIRM - self::DEMOTE_MARGIN => OpportunityStage::Confirmed,
                $fit >= self::FLOOR                  => OpportunityStage::Forming,
                default                              => OpportunityStage::Invalidated,
            },
            OpportunityStage::Active => match (true) {
                $fit >= self::ACTIVE - self::DEMOTE_MARGIN => OpportunityStage::Active,
                $fit >= self::FLOOR                        => OpportunityStage::Expiring,
                default                                    => OpportunityStage::Invalidated,
            },
            OpportunityStage::Expiring => match (true) {
                $fit >= self::ACTIVE => OpportunityStage::Active, // revived
                $fit >= self::FLOOR  => OpportunityStage::Expiring,
                default              => OpportunityStage::Invalidated,
            },
            OpportunityStage::Invalidated => OpportunityStage::Invalidated, // terminal for this setup
        };
    }

    private function progress(OpportunityStage $stage, float $fit): float
    {
        $p = match ($stage) {
            OpportunityStage::Forming     => (self::CONFIRM - self::FLOOR) > 0 ? ($fit - self::FLOOR) / (self::CONFIRM - self::FLOOR) : 0.0,
            OpportunityStage::Confirmed   => (self::ACTIVE - self::CONFIRM) > 0 ? ($fit - self::CONFIRM) / (self::ACTIVE - self::CONFIRM) : 0.0,
            OpportunityStage::Active      => 1.0,
            OpportunityStage::Expiring    => (self::ACTIVE - self::FLOOR) > 0 ? (self::ACTIVE - $fit) / (self::ACTIVE - self::FLOOR) : 0.0,
            OpportunityStage::Invalidated => 0.0,
        };

        return max(0.0, min(1.0, $p));
    }
}
