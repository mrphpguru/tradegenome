<?php

namespace App\Livewire\Trades;

use App\Domain\Trades\Repositories\Contracts\TradeRepository;
use Livewire\Component;
use Livewire\WithPagination;

class TradeIndex extends Component
{
    use WithPagination;

    protected $paginationTheme = 'tailwind';

    public function render(TradeRepository $trades)
    {
        return view('livewire.trades.trade-index', [
            'trades' => $trades->paginateForUser(auth()->id(), perPage: 25),
        ]);
    }
}
