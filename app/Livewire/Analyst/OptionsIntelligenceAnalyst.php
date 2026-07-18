<?php

namespace App\Livewire\Analyst;

use App\Domain\Analyst\OptionsIntelligence\OiMigrationProjector;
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

    /** The trader's previous visit to this session, so the page can say what changed since. */
    public ?string $sinceAt = null;

    /** The Capital Migration Heatmap is derived only while its modal is open — off the default poll path. */
    public bool $showMigration = false;

    /** Timeline window for the heatmap: full | 120 | 60 | 30 | custom. */
    public string $migrationWindow = '60';

    public ?string $migrationFrom = null;   // custom window start, IST 'H:i'

    public ?string $migrationTo = null;     // custom window end, IST 'H:i'

    public function openMigration(): void
    {
        $this->showMigration = true;
    }

    public function closeMigration(): void
    {
        $this->showMigration = false;
    }

    public function mount(): void
    {
        if ($this->date === '') {
            $this->date = ($this->latestSessionDate() ?? now())->format('Y-m-d');
        }
        $this->rememberVisit();
    }

    /** Changing the instrument or date invalidates the chosen expiry — fall back to nearest. */
    public function updatedUnderlying(): void
    {
        $this->expiry = '';
        $this->rememberVisit();
    }

    public function updatedDate(): void
    {
        $this->expiry = '';
        $this->rememberVisit();
    }

    /**
     * Read when the trader last looked at this exact session, then stamp now — so "Since you last
     * looked" measures from the prior visit, not from this render. Advances only on navigation
     * (mount / instrument / date change), never on the live poll.
     */
    private function rememberVisit(): void
    {
        $key = "oia.lastVisit.{$this->underlying}.{$this->date}";
        $this->sinceAt = session($key);
        session([$key => now()->toIso8601String()]);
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

        $since = $this->sinceAt !== null ? Carbon::parse($this->sinceAt) : null;
        $sinceUtterances = $result && $since
            ? array_values(array_filter($result->utterances, fn ($u) => $u->at->gt($since)))
            : [];

        $migration = null;
        if ($this->showMigration && $result) {
            [$mins, $from, $to] = match ($this->migrationWindow) {
                'full' => [null, null, null],
                '120' => [120, null, null],
                '30' => [30, null, null],
                'custom' => [null, $this->migrationFrom ?: null, $this->migrationTo ?: null],
                default => [60, null, null],
            };
            $migration = app(OiMigrationProjector::class)
                ->project($this->underlying, $this->date, $result->expiry, $mins, $from, $to);
        }

        return view('livewire.analyst.options-intelligence-analyst', [
            'result' => $result,
            'current' => $result?->current,
            'underlyings' => $this->underlyings(),
            'expiries' => $expiries,
            'status' => $this->status(),
            'sinceUtterances' => $sinceUtterances,
            'sinceAgo' => $since?->diffForHumans(),
            'migration' => $migration,
        ]);
    }
}
