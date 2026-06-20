<?php

namespace App\View\Composers;

use App\Domain\MarketData\Services\MarketStateEngine;
use App\Livewire\Market\Support\MarketStatePresenter;
use Illuminate\View\View;
use Throwable;

/**
 * MSE-1A · feeds the Trader's Cockpit (a Route::view, so no controller) its market
 * state. Resolves the Market State Engine, classifies the cockpit's instrument, and
 * shares the trader-language strings via MarketStatePresenter. Read-only; degrades to
 * the engine's honest Unknown copy if market data is unavailable.
 */
final class TraderCockpitComposer
{
    /** The instrument the cockpit hero currently focuses on. */
    private const INSTRUMENT = 'NIFTY';

    public function __construct(
        private readonly MarketStateEngine $engine,
        private readonly MarketStatePresenter $presenter,
    ) {}

    public function compose(View $view): void
    {
        try {
            $result = $this->engine->classify(self::INSTRUMENT);

            $view->with([
                'marketStateLabel' => $this->presenter->label($result),
                'marketStateCaption' => $this->presenter->caption($result),
                'marketStateConfidence' => $this->presenter->confidenceWord($result->primary->tier),
                'marketStateTransition' => $this->presenter->transitionLabel($result),
            ]);
        } catch (Throwable) {
            $view->with([
                'marketStateLabel' => 'Not enough data yet',
                'marketStateCaption' => null,
                'marketStateConfidence' => 'not enough signal yet',
                'marketStateTransition' => null,
            ]);
        }
    }
}
