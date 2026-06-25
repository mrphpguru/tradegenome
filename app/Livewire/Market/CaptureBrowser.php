<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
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

    #[Url] public string $underlying = '';
    #[Url] public string $source = '';
    #[Url] public string $status = '';
    #[Url] public string $exchange = '';
    #[Url] public string $from = '';      // captured_at >= this date (IST)
    #[Url] public string $to = '';        // captured_at <= this date (IST)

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
    }

    public function closeDetail(): void
    {
        $this->selectedId = null;
    }

    public function render()
    {
        $captures = OptionChainCapture::query()
            ->when($this->underlying !== '', fn ($q) => $q->where('underlying', $this->underlying))
            ->when($this->source !== '', fn ($q) => $q->where('source', $this->source))
            ->when($this->status !== '', fn ($q) => $q->where('status', $this->status))
            ->when($this->exchange !== '', fn ($q) => $q->where('exchange', $this->exchange))
            ->when($this->from !== '', fn ($q) => $q->where('captured_at', '>=', CarbonImmutable::parse($this->from, 'Asia/Kolkata')->startOfDay()))
            ->when($this->to !== '', fn ($q) => $q->where('captured_at', '<=', CarbonImmutable::parse($this->to, 'Asia/Kolkata')->endOfDay()))
            ->withCount('strikes')
            ->orderByDesc('captured_at')
            ->paginate(25);

        $selected = $this->selectedId !== null
            ? OptionChainCapture::with(['strikes' => fn ($q) => $q->orderBy('strike')])->find($this->selectedId)
            : null;

        return view('livewire.market.capture-browser', [
            'captures' => $captures,
            'selected' => $selected,
            'underlyings' => OptionChainCapture::query()->distinct()->orderBy('underlying')->pluck('underlying'),
            'sources' => OptionChainCapture::query()->distinct()->orderBy('source')->pluck('source'),
            'statuses' => OptionChainCapture::query()->distinct()->orderBy('status')->pluck('status'),
            'exchanges' => OptionChainCapture::query()->distinct()->orderBy('exchange')->pluck('exchange'),
        ]);
    }
}
