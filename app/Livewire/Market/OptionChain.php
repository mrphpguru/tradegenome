<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\OptionChainGridBuilder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Advanced option-chain surface — the classic CE | Strike | PE grid over the captured
 * warehouse. Live shows the latest 5-min capture; historical resolves the nearest
 * capture ≤ a chosen instant. Read-only: it renders whatever OptionChainGridBuilder
 * derives, holds no market data of its own.
 */
#[Layout('components.app-layout')]
#[Title('Option Chain')]
class OptionChain extends Component
{
    #[Url]
    public string $underlying = 'NIFTY';

    #[Url]
    public ?string $expiry = null;

    #[Url]
    public string $band = '10';

    #[Url]
    public string $mode = 'live';

    #[Url]
    public ?string $asOf = null;

    public function setUnderlying(string $underlying): void
    {
        $this->underlying = $underlying;
        $this->expiry = null;
    }

    public function setExpiry(string $expiry): void
    {
        $this->expiry = $expiry;
    }

    public function setBand(string $band): void
    {
        $this->band = $band;
    }

    public function goLive(): void
    {
        $this->mode = 'live';
        $this->asOf = null;
    }

    public function updatedAsOf(): void
    {
        if ($this->asOf !== null && $this->asOf !== '') {
            $this->mode = 'historical';
        }
    }

    public function render(OptionChainGridBuilder $builder)
    {
        $chain = $builder->build(
            $this->underlying,
            $this->expiry,
            $this->band,
            $this->mode === 'historical' ? $this->asOf : null,
        );

        return view('livewire.market.option-chain', [
            'chain' => $chain,
            'underlyings' => $builder->underlyings(),
            'expiries' => $builder->expiriesFor($this->underlying),
        ]);
    }
}
