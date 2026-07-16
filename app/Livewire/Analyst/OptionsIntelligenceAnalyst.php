<?php

namespace App\Livewire\Analyst;

use App\Domain\Analyst\OptionsIntelligence\OptionStructureReplay;
use App\Domain\MarketData\Models\OptionChainCapture;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Options Intelligence Analyst — replay surface (OIA R1, read-only slice).
 * Pick a session; watch the analyst's account of it: the few minutes it spoke, and how much of
 * the day it silently watched. This is the empirical view for calibrating the salience bar
 * against real warehouse data before the analyst is ever wired live. Global market data — no
 * user scoping (the chain is not user-owned).
 */
#[Layout('components.app-layout')]
class OptionsIntelligenceAnalyst extends Component
{
    public string $underlying = 'SENSEX';

    public string $date = '';

    public function mount(): void
    {
        if ($this->date === '') {
            $this->date = ($this->latestSessionDate() ?? now())->format('Y-m-d');
        }
    }

    /** Underlyings that actually have captures, for the picker. */
    public function underlyings(): array
    {
        return OptionChainCapture::query()
            ->whereIn('source', ['kotak', 'smartapi'])
            ->distinct()
            ->orderBy('underlying')
            ->pluck('underlying')
            ->all();
    }

    private function latestSessionDate(): ?Carbon
    {
        $latest = OptionChainCapture::query()
            ->where('underlying', $this->underlying)
            ->whereIn('source', ['kotak', 'smartapi'])
            ->max('captured_at');

        return $latest ? Carbon::parse($latest) : null;
    }

    /**
     * Whether the selected date is the current IST trading day. When it is, the page polls so new
     * captures surface on their own — the replay of "today" becomes a live tape (1-minute delayed,
     * the capture cadence). On any past date it stays a static replay.
     */
    public function isLive(): bool
    {
        return $this->date === now('Asia/Kolkata')->toDateString();
    }

    public function render(OptionStructureReplay $analyst)
    {
        $result = $this->date !== ''
            ? $analyst->forSession($this->underlying, $this->date)
            : null;

        return view('livewire.analyst.options-intelligence-analyst', [
            'result' => $result,
            'underlyings' => $this->underlyings(),
            'isLive' => $this->isLive(),
        ]);
    }
}
