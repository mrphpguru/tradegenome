<?php

namespace App\View\Composers;

use App\Domain\MarketData\Liquidity\Services\LiquidityEngine;
use App\Domain\MarketData\Opportunity\Services\OpportunityEngine;
use App\Domain\MarketData\Services\CockpitQuoteAssembler;
use App\Domain\MarketData\Services\MarketClock;
use App\Domain\MarketData\Services\MarketStateEngine;
use App\Livewire\Market\Support\LiquidityPresenter;
use App\Livewire\Market\Support\MarketStatePresenter;
use App\Livewire\Market\Support\OpportunityPresenter;
use Illuminate\View\View;
use Throwable;

/**
 * MSE-1A + OE-1 + LE-1A · feeds the Trader's Cockpit (a Route::view, so no controller)
 * its market state (MSE), current opportunity (OE), and liquidity (LE). Resolves the
 * three engines, classifies the cockpit's instrument, and shares the trader-language
 * strings via the three presenters. Read-only; degrades to honest "not enough data" /
 * "in open space" copy if anything fails.
 */
final class TraderCockpitComposer
{
    /** Selectable instruments (canonical symbol => dropdown label). NIFTY is the default. */
    private const INSTRUMENTS = [
        'NIFTY' => 'NIFTY · NSE Index',
        'BANKNIFTY' => 'BANKNIFTY · NSE Index',
        'NATURALGAS' => 'Natural Gas · MCX',
        'CRUDEOIL' => 'Crude Oil · MCX',
        'SENSEX' => 'SENSEX · BSE Index',
    ];

    public function __construct(
        private readonly MarketStateEngine $engine,
        private readonly MarketStatePresenter $presenter,
        private readonly OpportunityEngine $opportunities,
        private readonly OpportunityPresenter $opportunityPresenter,
        private readonly LiquidityEngine $liquidity,
        private readonly LiquidityPresenter $liquidityPresenter,
        private readonly CockpitQuoteAssembler $quotes,
        private readonly MarketClock $clock,
    ) {}

    public function compose(View $view): void
    {
        $symbol = $this->selectedSymbol();

        // The instrument picker (shared regardless of engine success/failure).
        $view->with([
            'cockpitSymbol' => $symbol,
            'cockpitSymbolLabel' => self::INSTRUMENTS[$symbol],
            'cockpitInstruments' => self::INSTRUMENTS,
        ]);

        try {
            // LE-1C · evaluate against the latest candle when the market is closed (so a
            // weekend doesn't read as STALE), real time when it's live. One anchor for all engines.
            $asOf = $this->clock->evaluationTime($symbol);

            $result = $this->engine->classify($symbol, $asOf);
            $classified = $result->primary->state->isClassified();

            $opportunity = $this->opportunities->forInstrument((int) auth()->id(), $symbol, $asOf);
            $op = $this->opportunityPresenter;

            $liquidity = $this->liquidity->analyze($symbol, $asOf);
            $lp = $this->liquidityPresenter;

            $quote = $this->quotes->forSymbol($symbol, $asOf);

            $view->with([
                // LE-1C · the evaluation timestamp shown on Card 1
                'cockpitAsOf' => $asOf->setTimezone('Asia/Kolkata')->format('d M Y H:i'),

                // Header quote (spot / future / intraday change / front expiry)
                'cockpitSpot' => $quote->spot,
                'cockpitFuture' => $quote->future,
                'cockpitChange' => $quote->change,
                'cockpitChangePct' => $quote->pctChange,
                'cockpitFutureExpiry' => $quote->futureExpiry,

                // MSE-1A · environment / confidence / contributors (MSE-owned)
                'marketStateLabel' => $this->presenter->label($result),
                'marketStateCaption' => $this->presenter->caption($result),
                'marketStateConfidence' => $this->presenter->confidenceWord($result->primary->tier),
                'marketStateTransition' => $this->presenter->transitionLabel($result),
                'marketStateScore' => $classified ? $result->primary->displayScore : null,
                'marketStatePercent' => $classified ? (int) round($result->primary->confidence * 100) : null,
                'marketStateTier' => $this->presenter->tierLabel($result->primary->tier),
                'marketStateContributors' => $this->presenter->contributors($result),

                // OE-1 · current opportunity (OE-owned)
                'opportunityName' => $op->name($opportunity),
                'opportunityPattern' => $op->pattern($opportunity),
                'opportunityThesis' => $op->thesis($opportunity),
                'opportunityEvidence' => $op->evidence($opportunity),
                'opportunityReliability' => $op->reliability($opportunity),
                'opportunityStage' => $op->stage($opportunity),

                // LE-1A · liquidity (LE-owned): barriers / next thing to watch / context / map
                'liquidityBarrierAbove' => $lp->barrier($liquidity->barrierAbove),
                'liquidityBarrierBelow' => $lp->barrier($liquidity->barrierBelow),
                'liquidityNextEvent' => $lp->nextEvent($liquidity->nextEvent),
                'liquidityMarketContext' => $lp->marketContext($liquidity->marketContext),
                'liquidityMap' => $lp->map($liquidity->map, $liquidity->currentPrice),
            ]);
        } catch (Throwable) {
            $view->with([
                'cockpitAsOf' => null,

                'cockpitSpot' => null,
                'cockpitFuture' => null,
                'cockpitChange' => null,
                'cockpitChangePct' => null,
                'cockpitFutureExpiry' => null,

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

                'liquidityBarrierAbove' => ['price' => '—', 'whySignificant' => []],
                'liquidityBarrierBelow' => ['price' => '—', 'whySignificant' => []],
                'liquidityNextEvent' => 'No significant liquidity nearby',
                'liquidityMarketContext' => 'In open space',
                'liquidityMap' => [],
            ]);
        }
    }

    /** The chosen instrument from ?symbol=, validated against the allow-list; NIFTY default. */
    private function selectedSymbol(): string
    {
        $requested = strtoupper(trim((string) request('symbol')));

        return array_key_exists($requested, self::INSTRUMENTS) ? $requested : 'NIFTY';
    }
}
