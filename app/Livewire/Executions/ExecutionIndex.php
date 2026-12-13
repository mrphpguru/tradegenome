<?php

namespace App\Livewire\Executions;

use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use Livewire\Component;
use Livewire\WithPagination;

class ExecutionIndex extends Component
{
    use WithPagination;

    protected $paginationTheme = 'tailwind';

    public string $search = '';

    public string $status = '';

    public string $environment = '';

    public string $market = '';

    public string $setup = '';

    public string $wallet = '';

    protected $queryString = [
        'search' => ['except' => ''],
        'status' => ['except' => ''],
        'environment' => ['except' => ''],
        'market' => ['except' => ''],
        'setup' => ['except' => ''],
        'wallet' => ['except' => ''],
    ];

    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function updatingStatus()
    {
        $this->resetPage();
    }

    public function updatingEnvironment()
    {
        $this->resetPage();
    }

    public function updatingMarket()
    {
        $this->resetPage();
    }

    public function updatingSetup()
    {
        $this->resetPage();
    }

    public function updatingWallet()
    {
        $this->resetPage();
    }

    public function resetFilters()
    {
        $this->reset(['search', 'status', 'environment', 'market', 'setup', 'wallet']);
        $this->resetPage();
    }

    public function render(StrategyExecutionRepository $executions)
    {
        $filters = [
            'search' => $this->search,
            'status' => $this->status,
            'environment' => $this->environment,
            'market' => $this->market,
            'setup' => $this->setup,
            'wallet' => $this->wallet,
        ];

        return view('livewire.executions.execution-index', [
            'executions' => $executions->listForUser(auth()->id(), 25, $filters),
        ]);
    }
}
