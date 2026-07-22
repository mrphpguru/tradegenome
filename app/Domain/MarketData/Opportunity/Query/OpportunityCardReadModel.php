<?php

namespace App\Domain\MarketData\Opportunity\Query;

use App\Domain\MarketData\Opportunity\DTOs\CanonicalSetup;
use App\Domain\MarketData\Opportunity\DTOs\OpportunityCardRead;
use App\Domain\MarketData\Opportunity\DTOs\OpportunityReading;
use App\Domain\MarketData\Opportunity\Services\OpportunityEngine;
use App\Domain\MarketData\Summary\Query\MarketSummaryReadModel;

/**
 * Read model for the Market Detail page's Opportunity card.
 *
 * NOT A NEW ENGINE. The project already has one — OpportunityEngine (OE-1), which composes
 * MarketState → OpportunityDetector → OpportunityLifecycle → Reliability. This projects that
 * engine's existing output onto the five reserved fields and borrows Market Summary's health
 * reads to say WHY there is nothing when there is nothing.
 *
 * The card answers "is there a trade worth preparing for?" and never "should I buy?". It carries
 * no buy/sell field, and the setup direction is deliberately not surfaced as an instruction — the
 * engine's own direction enum stays inside the engine.
 *
 * When no setup qualifies the card says so plainly rather than forcing one, and states the reason
 * in Current Status. That is the spec's requirement and the engine's own discipline: OE-1
 * short-circuits to no-opportunity whenever the market state it depends on is unreadable.
 */
final class OpportunityCardReadModel
{
    public function __construct(
        private readonly OpportunityEngine $engine,
        private readonly MarketSummaryReadModel $summary,
    ) {}

    public function for(string $symbol, int $userId): OpportunityCardRead
    {
        $symbol = strtoupper(trim($symbol));

        $result = $this->engine->forInstrument($userId, $symbol);
        $summary = $this->summary->for($symbol);

        if (! $result->hasOpportunity() || $result->primary === null) {
            return OpportunityCardRead::none(
                status: $this->whyNothing($result->reason, $summary->overallHealth),
                missing: $this->missing(null, $summary->overallHealth),
                asOf: $summary->asOf,
            );
        }

        $reading = $result->primary;
        $setup = CanonicalSetup::fromEngineKey($reading->pattern);

        // Fail closed: an engine setup with no canonical mapping is NOT surfaced under its own
        // name. Adding a setup must be a deliberate product act, not a side effect of a detector.
        if ($setup === CanonicalSetup::NONE) {
            return OpportunityCardRead::none(
                status: 'Nothing qualifying',
                missing: $this->missing(null, $summary->overallHealth),
                asOf: $summary->asOf,
            );
        }

        return new OpportunityCardRead(
            setup: $setup,
            stage: $this->stage($reading),
            reliability: $this->reliability($reading),
            currentStatus: $this->status($reading),
            missingEvidence: $this->missing($reading, $summary->overallHealth),
            asOf: $summary->asOf,
            qualified: true,
        );
    }

    /**
     * Why there is no setup, in the engine's own terms. A stale or unreadable market state is the
     * common case outside market hours and is reported as such, not as an absence of opportunity.
     */
    private function whyNothing(?string $reason, ?string $overallHealth): ?string
    {
        if ($overallHealth !== null && str_starts_with($overallHealth, 'Mixed')) {
            return 'Market conflict';
        }

        return match ($reason) {
            'STALE_DATA', 'MSE_UNKNOWN' => 'Market state unreadable',
            'WARMUP' => 'Warming up',
            'NO_SETUP' => 'Nothing qualifying',
            default => $reason !== null ? ucfirst(strtolower(str_replace('_', ' ', $reason))) : null,
        };
    }

    /** The engine's lifecycle stage, with how far through it the setup is. */
    private function stage(OpportunityReading $reading): string
    {
        $stage = ucfirst($reading->stage->value);
        $progress = (int) round($reading->stageProgress * 100);

        return $progress > 0 ? sprintf('%s · %d%%', $stage, $progress) : $stage;
    }

    /**
     * The engine's reliability tier with the sample behind it. Below the required sample the tier
     * is stated as validating and the counts shown, never rounded up into confidence the record
     * does not support.
     */
    private function reliability(OpportunityReading $reading): string
    {
        $r = $reading->reliability;

        if (! $r->sufficient) {
            return sprintf('Validating · n=%d, need %d', $r->sampleSize, $r->needed);
        }

        return sprintf('%s · %d%% over %d', ucfirst($r->tier->value), (int) round(($r->winRate ?? 0) * 100), $r->sampleSize);
    }

    /**
     * What the trader is doing right now, derived from the lifecycle stage. Deliberately worded as
     * observation — "Watching", "Preparing" — never as an instruction to act.
     */
    private function status(OpportunityReading $reading): string
    {
        return match ($reading->stage->value) {
            'forming' => 'Watching',
            'confirmed' => 'Preparing',
            'active' => 'In play',
            'expiring' => 'Fading',
            'invalidated' => 'Invalidated',
            default => 'Watching',
        };
    }

    /**
     * What is absent. Conflict between engines is named explicitly per the spec, because a
     * disagreement is the most useful thing the card can report — it is why a setup that otherwise
     * looks fine should not be prepared for yet.
     */
    private function missing(?OpportunityReading $reading, ?string $overallHealth): ?string
    {
        if ($overallHealth !== null && str_starts_with($overallHealth, 'Mixed')) {
            return 'Structure and options disagree';
        }

        if ($reading === null) {
            return $overallHealth === null ? 'No readable market state' : null;
        }

        if (! $reading->reliability->sufficient) {
            return sprintf('Reliability sample (%d of %d)', $reading->reliability->sampleSize, $reading->reliability->needed);
        }

        return $reading->stage->value === 'forming' ? 'Stage confirmation' : null;
    }
}
