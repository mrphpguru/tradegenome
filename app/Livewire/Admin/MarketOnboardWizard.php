<?php

namespace App\Livewire\Admin;

use App\Domain\MarketData\Onboard\CatalogueSuggestion;
use App\Domain\MarketData\Onboard\CatalogueSuggestQuery;
use App\Domain\MarketData\Onboard\MarketOnboardRequest;
use App\Domain\MarketData\Onboard\MarketOnboardService;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Isolated onboard wizard — ticks/search must NOT re-render the parent control center
 * (collecting table + platform estimator). Catalogue search is debounced; package ticks are
 * Alpine-local until Review syncs once to the server.
 *
 * @see docs/api-work/MARKET_ONBOARD_PAGE.md
 */
class MarketOnboardWizard extends Component
{
    public string $onboardQuery = '';

    /** @var list<array<string, mixed>> */
    public array $suggestions = [];

    /** @var array<string, mixed>|null */
    public ?array $selected = null;

    /** @var array<string, mixed>|null */
    public ?array $onboardProposal = null;

    public bool $acknowledgeOnboardBudget = false;

    public string $onboardReason = '';

    /**
     * Existing selection for the selected instrument, or null for a fresh onboard.
     *
     * Non-null puts the wizard in edit mode: Alpine hydrates the ticks from it, and Save syncs the
     * whole package set rather than only adding to it.
     *
     * @var array<string, mixed>|null
     */
    public ?array $prefill = null;

    public function updatedOnboardQuery(CatalogueSuggestQuery $suggest): void
    {
        $q = trim($this->onboardQuery);
        if (mb_strlen($q) < 2) {
            $this->suggestions = [];

            return;
        }

        $this->suggestions = array_map(
            fn ($s) => $s->toArray(),
            $suggest->suggest($q, 10),
        );
    }

    /**
     * Venue is part of the identity: RELIANCE on NSE and on BSE are different contracts with
     * different expiry calendars, so a symbol alone cannot resolve a selection.
     */
    public function selectSuggestion(string $symbol, string $venue, CatalogueSuggestQuery $suggest, MarketOnboardService $onboard): void
    {
        $hit = $suggest->findByName($symbol, $venue);

        if ($hit === null) {
            $fromList = collect($this->suggestions)->first(
                fn ($s) => ($s['symbol'] ?? '') === $symbol && ($s['venue'] ?? '') === $venue
            );
            if (! is_array($fromList)) {
                return;
            }
            $this->selected = $fromList;
        } else {
            $this->selected = $hit->toArray();
        }

        $this->suggestions = [];
        $this->onboardQuery = (string) ($this->selected['display_name'] ?? $symbol);
        $this->onboardProposal = null;
        $this->acknowledgeOnboardBudget = false;

        // Reaching an already-collecting instrument through search must land on the same screen as
        // reaching it through Edit — otherwise the form silently under-reports what is collected.
        $this->prefill = $onboard->currentSelection(
            (string) ($this->selected['symbol'] ?? $symbol),
            (string) ($this->selected['venue'] ?? $venue),
        );
    }

    /** Open an already-collecting instrument for editing, from the collecting list. */
    #[On('edit-instrument')]
    public function editInstrument(string $symbol, string $venue, CatalogueSuggestQuery $suggest, MarketOnboardService $onboard): void
    {
        $this->selectSuggestion($symbol, $venue, $suggest, $onboard);
        $this->dispatch('market-onboard-focus');
    }

    public function clearSelection(): void
    {
        $this->selected = null;
        $this->onboardProposal = null;
        $this->onboardQuery = '';
        $this->suggestions = [];
        $this->acknowledgeOnboardBudget = false;
        $this->onboardReason = '';
        $this->prefill = null;
    }

    public function isEditing(): bool
    {
        return $this->prefill !== null;
    }

    /**
     * @param  array<string, mixed>  $picks  Alpine-synced package choices (one round-trip)
     */
    public function proposeOnboard(array $picks, MarketOnboardService $onboard): void
    {
        if ($this->selected === null || ! ($this->selected['onboardable'] ?? true)) {
            $this->addError('onboard', $this->selected['unavailable_reason'] ?? 'Nothing selected.');

            return;
        }

        try {
            $request = $this->requestFromPicks($picks);
            $this->onboardProposal = $onboard->propose($request);
            $this->acknowledgeOnboardBudget = false;
        } catch (\Throwable $e) {
            $this->addError('onboard', $e->getMessage());
            $this->onboardProposal = null;
        }
    }

    public function discardOnboardProposal(): void
    {
        $this->onboardProposal = null;
        $this->acknowledgeOnboardBudget = false;
    }

    /**
     * @param  array<string, mixed>  $picks
     */
    public function confirmOnboard(array $picks, MarketOnboardService $onboard): void
    {
        if ($this->onboardProposal === null) {
            return;
        }

        try {
            $request = $this->requestFromPicks($picks !== [] ? $picks : ($this->onboardProposal['request'] ?? []));
            $fresh = $onboard->propose($request);

            if (($fresh['requires_budget_ack'] ?? false) && ! $this->acknowledgeOnboardBudget) {
                $this->addError('acknowledgeOnboardBudget', 'Acknowledge the storage impact to proceed.');
                $this->onboardProposal = $fresh;

                return;
            }

            $result = $onboard->apply(
                $request,
                (int) auth()->id(),
                $this->onboardReason !== '' ? $this->onboardReason : null,
            );

            $wasEditing = $this->isEditing();
            $this->clearSelection();
            session()->flash(
                'status',
                ($wasEditing ? 'Updated. Now collecting: ' : 'Collecting: ')
                    .implode(', ', $result['packages_enabled'])
                    .'. Anything removed was stopped, not deleted — history is kept.',
            );
            $this->dispatch('market-onboarded');
        } catch (\Throwable $e) {
            $this->addError('onboard', $e->getMessage());
        }
    }

    /** @param  array<string, mixed>  $picks */
    private function requestFromPicks(array $picks): MarketOnboardRequest
    {
        $s = $this->selected ?? [];

        // Prefer picks from Alpine; fall back to proposal.request on confirm-without-picks.
        $data = array_merge($this->onboardProposal['request'] ?? [], $picks, [
            'symbol' => $s['symbol'] ?? ($picks['symbol'] ?? ''),
            'display_name' => $s['display_name'] ?? ($picks['display_name'] ?? ''),
            'market_type' => $s['market_type'] ?? ($picks['market_type'] ?? CatalogueSuggestion::TYPE_EQUITY),
            'venue' => $s['venue'] ?? ($picks['venue'] ?? 'NSE'),
            'replace_existing' => $this->isEditing(),
        ]);

        return MarketOnboardRequest::fromArray($data);
    }

    public function render()
    {
        return view('livewire.admin.market-onboard-wizard');
    }
}
