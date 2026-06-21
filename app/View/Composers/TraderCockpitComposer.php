<?php

namespace App\View\Composers;

use App\Domain\MarketData\Opportunity\Services\OpportunityEngine;
use App\Domain\MarketData\Services\MarketStateEngine;
use App\Livewire\Market\Support\MarketStatePresenter;
use App\Livewire\Market\Support\OpportunityPresenter;
use Illuminate\View\View;
use Throwable;

/**
 * MSE-1A + OE-1 · feeds the Trader's Cockpit (a Route::view, so no controller) its
 * market state (MSE) and current opportunity (OE). Resolves both engines, classifies
 * the cockpit's instrument, and shares the trader-language strings via the two
 * presenters. Read-only; degrades to honest "not enough data" copy if anything fails.
 */
final class TraderCockpitComposer
{
    /** The instrument the cockpit hero currently focuses on. */
    private const INSTRUMENT = 'NIFTY';

    public function __construct(
        private readonly MarketStateEngine $engine,
        private readonly MarketStatePresenter $presenter,
        private readonly OpportunityEngine $opportunities,
        private readonly OpportunityPresenter $opportunityPresenter,
    ) {}

    public function compose(View $view): void
    {
        try {
            $result = $this->engine->classify(self::INSTRUMENT);
            $classified = $result->primary->state->isClassified();

            $opportunity = $this->opportunities->forInstrument((int) auth()->id(), self::INSTRUMENT);
            $op = $this->opportunityPresenter;

            $view->with([
                // MSE-1A · environment / confidence / contributors (do not change — MSE-owned)
                'marketStateLabel' => $this->presenter->label($result),
                'marketStateCaption' => $this->presenter->caption($result),
                'marketStateConfidence' => $this->presenter->confidenceWord($result->primary->tier),
                'marketStateTransition' => $this->presenter->transitionLabel($result),
                'marketStateScore' => $classified ? $result->primary->displayScore : null,
                'marketStatePercent' => $classified ? (int) round($result->primary->confidence * 100) : null,
                'marketStateTier' => $this->presenter->tierLabel($result->primary->tier),
                'marketStateContributors' => $this->presenter->contributors($result),

                // OE-1 · current opportunity (Name / Pattern / Thesis / Evidence / Reliability / Lifecycle)
                'opportunityName' => $op->name($opportunity),
                'opportunityPattern' => $op->pattern($opportunity),
                'opportunityThesis' => $op->thesis($opportunity),
                'opportunityEvidence' => $op->evidence($opportunity),
                'opportunityReliability' => $op->reliability($opportunity),
                'opportunityStage' => $op->stage($opportunity),
            ]);
        } catch (Throwable) {
            $view->with([
                'marketStateLabel' => 'Not enough data yet',
                'marketStateCaption' => null,
                'marketStateConfidence' => 'not enough signal yet',
                'marketStateTransition' => null,
                'marketStateScore' => null,
                'marketStatePercent' => null,
                'marketStateTier' => '—',
                'marketStateContributors' => [],

                'opportunityName' => 'No active setup',
                'opportunityPattern' => '—',
                'opportunityThesis' => null,
                'opportunityEvidence' => [],
                'opportunityReliability' => 'Not enough data yet',
                'opportunityStage' => null,
            ]);
        }
    }
}
