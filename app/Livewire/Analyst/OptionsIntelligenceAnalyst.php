<?php

namespace App\Livewire\Analyst;

use App\Domain\Analyst\OptionsIntelligence\OptionStructureReplay;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Services\MarketSession;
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

    public string $expiry = '';

    public function mount(): void
    {
        if ($this->date === '') {
            $this->date = ($this->latestSessionDate() ?? now())->format('Y-m-d');
        }
    }

    /** Changing the instrument or date invalidates the chosen expiry — fall back to nearest. */
    public function updatedUnderlying(): void
    {
        $this->expiry = '';
    }

    public function updatedDate(): void
    {
        $this->expiry = '';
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
     * Live only when the selected date is today (IST) AND this underlying's market is currently
     * open — not merely because the date is today. 'live' polls; 'closed' is today after the bell;
     * 'replay' is any past date.
     */
    public function status(): string
    {
        if ($this->date !== now('Asia/Kolkata')->toDateString()) {
            return 'replay';
        }

        return app(MarketSession::class)->isOpen($this->sessionKey()) ? 'live' : 'closed';
    }

    /** The market-hours window key for the selected underlying (nse | nse_stk | mcx). */
    private function sessionKey(): string
    {
        foreach (config('marketdata.capture.underlyings', []) as $u) {
            if (($u['name'] ?? null) === $this->underlying) {
                return $u['session'] ?? 'nse';
            }
        }

        return 'nse';
    }

    public function render(OptionStructureReplay $analyst)
    {
        $expiries = $this->date !== '' ? $analyst->expiriesFor($this->underlying, $this->date) : [];

        // Keep the selection valid: if the chosen expiry isn't in this session, use the nearest.
        if ($this->expiry !== '' && ! in_array($this->expiry, array_column($expiries, 'expiry'), true)) {
            $this->expiry = '';
        }

        $result = $this->date !== ''
            ? $analyst->forSession($this->underlying, $this->date, $this->expiry ?: null)
            : null;

        return view('livewire.analyst.options-intelligence-analyst', [
            'result' => $result,
            'underlyings' => $this->underlyings(),
            'expiries' => $expiries,
            'status' => $this->status(),
        ]);
    }
}
