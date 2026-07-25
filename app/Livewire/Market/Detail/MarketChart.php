<?php

namespace App\Livewire\Market\Detail;

use App\Domain\MarketData\Chart\Query\ChartReadModel;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Section 11 · Chart — the primary visual workspace, and the canvas every future visual engine
 * renders on (Price Structure, Liquidity, Option Walls, Trade Replay, Journal, AI). Sprint 8 ships
 * the foundation only: a live candlestick chart anchored to the shared MarketContext, fed by
 * ChartReadModel. No overlays, indicators, drawing tools or replay — those land as overlay
 * providers on the seam this component already carries. See docs/architecture/CHART_ARCHITECTURE.md.
 *
 * The chart canvas is JS-owned (lightweight-charts) and marked wire:ignore, so Livewire never
 * touches it. Data flows in via events: `chart-reload` (timeframe change → full redraw) and
 * `chart-tick` (poll → tail upsert).
 *
 * PD-1 (product review 2026-07-25): the chart is a CONSUMER of the page timeframe, not its owner. The
 * one "Analysis Timeframe" selector lives in the page header; when it changes, the page dispatches
 * `page-timeframe-changed` and the chart reloads. The chart exposes no timeframe control of its own.
 */
class MarketChart extends Component
{
    public string $symbol = '';

    public string $timeframe = '15m';

    public function mount(string $symbol = '', ?string $timeframe = null): void
    {
        $this->symbol = strtoupper(trim($symbol));
        if ($timeframe !== null) {
            $this->timeframe = $timeframe;
        }
    }

    /** Consume the page's timeframe change — reload the canvas for the new timeframe. */
    #[On('page-timeframe-changed')]
    public function reloadForTimeframe(string $timeframe, ChartReadModel $charts): void
    {
        $this->timeframe = $timeframe;
        $this->dispatch('chart-reload', chart: $charts->for($this->symbol, $timeframe)->toArray());
    }

    /** Polled live refresh — dispatches only the tail so the JS upserts without resetting the view. */
    public function tick(ChartReadModel $charts): void
    {
        $read = $charts->for($this->symbol, $this->timeframe);
        if ($read->hasData) {
            $this->dispatch('chart-tick', symbol: $this->symbol, tail: $read->tail());
        }
    }

    public function render(ChartReadModel $charts)
    {
        return view('livewire.market.detail.market-chart', [
            'chart' => $charts->for($this->symbol, $this->timeframe),
        ]);
    }
}
