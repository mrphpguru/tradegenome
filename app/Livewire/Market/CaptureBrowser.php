<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Data Explorer — read-only browser over the option-chain warehouse (option_chain_captures +
 * option_chain_strikes). Lets the owner see exactly what is being saved per provider, filter it,
 * and drill into a capture's strike grid. The `source` column is shown prominently so this
 * doubles as the provider-provenance audit once multi-provider capture (Layer A) is live.
 * Global market data — not user-scoped — gated by the route's auth+verified middleware.
 */
class CaptureBrowser extends Component
{
    use WithPagination;

    #[Url]
    public string $underlying = '';

    #[Url]
    public string $source = '';

    #[Url]
    public string $status = '';

    #[Url]
    public string $exchange = '';

    #[Url]
    public string $from = '';      // captured_at >= this date (IST)

    #[Url]
    public string $to = '';        // captured_at <= this date (IST)

    public ?int $selectedId = null;

    /** Any filter change resets pagination; selecting a row to inspect does not. */
    public function updated(string $name): void
    {
        if ($name !== 'selectedId') {
            $this->resetPage();
        }
    }

    public function inspect(int $id): void
    {
        $this->selectedId = $id;
        // Fired after the re-render/morph so the browser can scroll to the freshly rendered grid.
        $this->dispatch('strikes-inspected');
    }

    public function closeDetail(): void
    {
        $this->selectedId = null;
    }

    /** True when any filter is active — drives the "clear" affordance + empty-state copy. */
    public function hasFilters(): bool
    {
        return $this->underlying !== '' || $this->source !== '' || $this->status !== ''
            || $this->exchange !== '' || $this->from !== '' || $this->to !== '';
    }

    public function clearFilters(): void
    {
        $this->reset(['underlying', 'source', 'status', 'exchange', 'from', 'to']);
        $this->resetPage();
    }

    /** Base query with the current filters applied — reused by the list and the summary stats. */
    private function filtered(): Builder
    {
        return OptionChainCapture::query()
            ->when($this->underlying !== '', fn ($q) => $q->where('underlying', $this->underlying))
            ->when($this->source !== '', fn ($q) => $q->where('source', $this->source))
            ->when($this->status !== '', fn ($q) => $q->where('status', $this->status))
            ->when($this->exchange !== '', fn ($q) => $q->where('exchange', $this->exchange))
            ->when($this->from !== '', fn ($q) => $q->where('captured_at', '>=', CarbonImmutable::parse($this->from, 'Asia/Kolkata')->startOfDay()))
            ->when($this->to !== '', fn ($q) => $q->where('captured_at', '<=', CarbonImmutable::parse($this->to, 'Asia/Kolkata')->endOfDay()));
    }

    public function render()
    {
        $captures = $this->filtered()
            ->withCount('strikes')
            ->orderByDesc('captured_at')
            ->paginate(25);

        $latest = $this->filtered()->max('captured_at');

        $stats = [
            'matched' => $captures->total(),
            'total' => OptionChainCapture::query()->count(),
            'underlyings' => (int) $this->filtered()->distinct()->count('underlying'),
            'providers' => (int) $this->filtered()->distinct()->count('source'),
            'latest' => $latest !== null ? CarbonImmutable::parse($latest) : null,
        ];

        $selected = $this->selectedId !== null
            ? OptionChainCapture::with(['strikes' => fn ($q) => $q->orderBy('strike')])->find($this->selectedId)
            : null;

        return view('livewire.market.capture-browser', [
            'captures' => $captures,
            'stats' => $stats,
            'selected' => $selected,
            'detail' => $selected !== null ? $this->buildChainDetail($selected) : null,
            'underlyings' => OptionChainCapture::query()->distinct()->orderBy('underlying')->pluck('underlying'),
            'sources' => OptionChainCapture::query()->distinct()->orderBy('source')->pluck('source'),
            'statuses' => OptionChainCapture::query()->distinct()->orderBy('status')->pluck('status'),
            'exchanges' => OptionChainCapture::query()->distinct()->orderBy('exchange')->pluck('exchange'),
        ]);
    }

    /**
     * Turn a capture's raw strike rows into an option-chain OI profile: per-strike bar
     * widths (relative to the largest OI on the board), board totals, PCR, and the
     * support/resistance walls (max PE / max CE OI strikes). Pure derive-on-read — no
     * storage, no interpretation beyond arithmetic.
     *
     * @return array<string, mixed>
     */
    private function buildChainDetail(OptionChainCapture $capture): array
    {
        $strikes = $capture->strikes;
        $maxOi = max(1, (int) $strikes->max('ce_oi'), (int) $strikes->max('pe_oi'));
        $totalCe = (int) $strikes->sum('ce_oi');
        $totalPe = (int) $strikes->sum('pe_oi');
        $maxCeStrike = (float) ($strikes->sortByDesc('ce_oi')->first()?->strike ?? 0);
        $maxPeStrike = (float) ($strikes->sortByDesc('pe_oi')->first()?->strike ?? 0);
        $atm = $capture->atm_strike !== null ? (float) $capture->atm_strike : null;

        $rows = $strikes->map(fn ($s) => [
            'strike' => (float) $s->strike,
            'ce_oi' => (int) $s->ce_oi,
            'pe_oi' => (int) $s->pe_oi,
            'ce_ltp' => $s->ce_ltp,
            'pe_ltp' => $s->pe_ltp,
            'ce_volume' => (int) $s->ce_volume,
            'pe_volume' => (int) $s->pe_volume,
            'ce_pct' => (int) round(((int) $s->ce_oi) / $maxOi * 100),
            'pe_pct' => (int) round(((int) $s->pe_oi) / $maxOi * 100),
            'is_atm' => $atm !== null && (float) $s->strike === $atm,
            'is_max_ce' => (float) $s->strike === $maxCeStrike && $maxCeStrike > 0,
            'is_max_pe' => (float) $s->strike === $maxPeStrike && $maxPeStrike > 0,
        ])->all();

        return [
            'rows' => $rows,
            'totalCe' => $totalCe,
            'totalPe' => $totalPe,
            'pcr' => $totalCe > 0 ? round($totalPe / $totalCe, 2) : null,
            'maxCeStrike' => $maxCeStrike,
            'maxPeStrike' => $maxPeStrike,
            'atm' => $atm,
        ];
    }
}
